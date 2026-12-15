<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';

/** Admin config, TOTP and audit helpers. No dependencies outside PHP. */

function admin_config_file(): string
{
    return af_data_path('admin', 0700) . '/config.json';
}

function admin_config_load(): ?array
{
    $cfg = af_read_json(admin_config_file(), []);
    if (!is_array($cfg) || empty($cfg['admin_path']) || empty($cfg['password_hash']) || empty($cfg['totp_secret'])) {
        return null;
    }
    $cfg['allow_ips'] = is_array($cfg['allow_ips'] ?? null) ? $cfg['allow_ips'] : [];
    $cfg['username'] = (string) ($cfg['username'] ?? 'admin');
    $cfg['totp_enabled'] = array_key_exists('totp_enabled', $cfg) ? (bool) $cfg['totp_enabled'] : true;
    return $cfg;
}

function admin_config_save(array $cfg): bool
{
    $cfg['updated_at'] = gmdate('c');
    return af_write_json(admin_config_file(), $cfg, 0600);
}

function admin_generate_path(): string
{
    return '/ops-' . bin2hex(random_bytes(16)) . '/';
}

function admin_base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    for ($i = 0, $len = strlen($data); $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $chunk = str_pad($chunk, 5, '0');
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function admin_base32_decode(string $encoded): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $encoded = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $encoded) ?? '');
    $bits = '';
    for ($i = 0, $len = strlen($encoded); $i < $len; $i++) {
        $pos = strpos($alphabet, $encoded[$i]);
        if ($pos === false) {
            continue;
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function admin_totp_code(string $secret, ?int $step = null, int $digits = 6, int $period = 30): string
{
    $step ??= intdiv(time(), $period);
    $key = admin_base32_decode($secret);
    $binary = pack('N2', 0, $step);
    $hash = hash_hmac('sha1', $binary, $key, true);
    $offset = ord(substr($hash, -1)) & 0x0F;
    $part = substr($hash, $offset, 4);
    $value = unpack('N', $part)[1] & 0x7FFFFFFF;
    $mod = 10 ** $digits;
    return str_pad((string) ($value % $mod), $digits, '0', STR_PAD_LEFT);
}

function admin_totp_verify(string $secret, string $code, int $window = 1): bool
{
    $code = preg_replace('/\D/', '', $code) ?? '';
    if (strlen($code) !== 6) {
        return false;
    }
    $step = intdiv(time(), 30);
    for ($i = -$window; $i <= $window; $i++) {
        if (hash_equals(admin_totp_code($secret, $step + $i), $code)) {
            return true;
        }
    }
    return false;
}

function admin_totp_uri(string $secret, string $label = 'AI Friendly'): string
{
    return 'otpauth://totp/' . rawurlencode($label) . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode('AI Friendly') . '&digits=6&period=30';
}

function admin_qr_uri(string $secret, string $username = 'admin'): string
{
    return admin_totp_uri($secret, 'AI Friendly:' . $username);
}

function admin_qr_file(): string
{
    return af_data_path('admin', 0700) . '/totp-qr.png';
}

/** Generate the QR once from the stored secret; the web page only reads it. */
function admin_generate_qr_png(string $secret, string $username = 'admin'): bool
{
    $uri = admin_qr_uri($secret, $username);
    $file = admin_qr_file();
    $cmd = 'qrencode -o ' . escapeshellarg($file) . ' -s 8 -m 4 -l M ' . escapeshellarg($uri) . ' 2>/dev/null';
    $out = [];
    $code = 1;
    @exec($cmd, $out, $code);
    if ($code !== 0 || !is_file($file)) {
        return false;
    }
    @chmod($file, 0600);
    return true;
}

function admin_ip_allowed(array $cfg): bool
{
    $allow = $cfg['allow_ips'] ?? [];
    if (!is_array($allow) || $allow === []) {
        return true;
    }
    $ip = function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    foreach ($allow as $entry) {
        $entry = (string) $entry;
        if ($ip === $entry) {
            return true;
        }
        if (str_contains($entry, '/') && function_exists('cidr_match') && cidr_match($ip, $entry)) {
            return true;
        }
    }
    return false;
}

function admin_audit(string $action, string $target = '', array $detail = []): void
{
    $ip = function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    af_append_jsonl(af_data_path('admin', 0700) . '/audit.jsonl', [
        'at' => gmdate('c'),
        'actor' => 'admin',
        'action' => $action,
        'target' => $target,
        'ip_hash' => $ip !== '' ? hash('sha256', $ip . '|aifriendly-admin') : '',
        'ua' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 160),
        'detail' => $detail,
    ]);
}

function admin_clear_sessions(string $exceptId = ''): void
{
    $except = $exceptId !== '' ? 'sess_' . $exceptId : '';
    foreach (glob(af_data_path('admin/sessions', 0700) . '/*') ?: [] as $file) {
        if (is_file($file) && ($except === '' || basename($file) !== $except)) {
            @unlink($file);
        }
    }
}

function admin_recent_audit(int $limit = 12): array
{
    $rows = af_read_jsonl(af_data_path('admin', 0700) . '/audit.jsonl');
    return array_slice(array_reverse($rows), 0, max(1, $limit));
}

function admin_notify_set(?string $email, ?string $webhook): array
{
    $cfg = af_read_json(admin_config_file(), []);
    if (!is_array($cfg) || $cfg === []) {
        throw new RuntimeException('Run bin/admin init first.');
    }
    if ($email !== null) {
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid notification email.');
        }
        $cfg['notify_email'] = $email;
    }
    if ($webhook !== null) {
        if ($webhook !== '' && !filter_var($webhook, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Invalid webhook URL.');
        }
        $cfg['notify_webhook'] = $webhook;
    }
    if (empty($cfg['webhook_secret'])) {
        $cfg['webhook_secret'] = bin2hex(random_bytes(24));
    }
    if (!admin_config_save($cfg)) {
        throw new RuntimeException('Cannot save the admin config.');
    }
    return $cfg;
}
