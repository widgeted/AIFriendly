<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/inbox.php';

/** Private operator notifications. Never blocks or fails a form submission. */

function notify_config(): array
{
    $cfg = af_read_json(af_data_path('admin', 0700) . '/config.json', []);
    return [
        'email' => trim((string) ($cfg['notify_email'] ?? '')),
        'webhook' => trim((string) ($cfg['notify_webhook'] ?? '')),
        'secret' => (string) ($cfg['webhook_secret'] ?? ''),
    ];
}

function notify_admin_url(array $record): string
{
    $cfg = af_read_json(af_data_path('admin', 0700) . '/config.json', []);
    $path = (string) ($cfg['admin_path'] ?? '');
    if ($path === '') {
        return '';
    }
    return 'https://aifriendly.fyi' . $path . '?page=record&id=' . rawurlencode((string) ($record['id'] ?? ''));
}

function notify_payload(array $record): array
{
    $spam = (int) ($record['spam_score'] ?? 0);
    return [
        'event' => 'form.submitted',
        'id' => (string) ($record['id'] ?? ''),
        'created_at' => (string) ($record['created_at'] ?? ''),
        'type' => (string) ($record['type'] ?? 'contact'),
        'name' => (string) ($record['name'] ?? ''),
        'email' => (string) ($record['email'] ?? ''),
        'subject' => (string) ($record['subject'] ?? ''),
        'url' => (string) ($record['url'] ?? ''),
        'level' => (string) ($record['level'] ?? ''),
        'message' => (string) ($record['message'] ?? ''),
        'evidence' => (string) ($record['evidence'] ?? ''),
        'spam_score' => $spam,
        'spam' => (bool) ($record['spam'] ?? false),
        'spam_reasons' => array_values((array) ($record['spam_reasons'] ?? [])),
        'admin_url' => notify_admin_url($record),
    ];
}

function notify_log(string $channel, string $status, array $record): void
{
    af_append_jsonl(af_data_path('admin', 0700) . '/notifications.log', [
        'at' => gmdate('c'),
        'id' => (string) ($record['id'] ?? ''),
        'type' => (string) ($record['type'] ?? ''),
        'spam' => (bool) ($record['spam'] ?? false),
        'spam_score' => (int) ($record['spam_score'] ?? 0),
        'channel' => $channel,
        'status' => $status,
    ]);
}

function notify_webhook_is_safe(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return false;
    }
    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower((string) $parts['host']);
    if ($scheme === 'https') {
        return true;
    }
    // Local loopback HTTP is allowed only for the operator's own test receiver.
    return $scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
}

function notify_send_webhook(string $url, array $record, string $secret): bool
{
    if (!notify_webhook_is_safe($url) || !function_exists('curl_init')) {
        return false;
    }
    $body = json_encode(notify_payload($record), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false) {
        return false;
    }
    $headers = [
        'Content-Type: application/json',
        'User-Agent: AI-Friendly-Ops/1.0',
        'X-AI-Friendly-Event: form.submitted',
    ];
    if ($secret !== '') {
        $headers[] = 'X-AI-Friendly-Signature: sha256=' . hash_hmac('sha256', $body, $secret);
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
    ]);
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($response === false || $status < 200 || $status >= 300) {
        error_log('notify webhook failed: ' . ($error !== '' ? $error : 'HTTP ' . $status));
        return false;
    }
    return true;
}

function notify_send_email(string $to, array $record): bool
{
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('mail')) {
        return false;
    }
    $type = (string) ($record['type'] ?? 'contact');
    $spam = (int) ($record['spam_score'] ?? 0);
    $prefix = $spam >= 4 ? '[SPAM ' . $spam . '] ' : '';
    $subject = $prefix . 'AI Friendly: new ' . $type . ' from ' . preg_replace('/[\r\n]+/', ' ', (string) ($record['name'] ?? 'someone'));
    $lines = [
        'New ' . $type . ' submission',
        'ID: ' . ($record['id'] ?? ''),
        'Time: ' . ($record['created_at'] ?? ''),
        'Name: ' . ($record['name'] ?? ''),
        'Email: ' . ($record['email'] ?? ''),
        'Subject: ' . ($record['subject'] ?? ''),
        'URL: ' . ($record['url'] ?? ''),
        'Level: ' . ($record['level'] ?? ''),
        'Spam score: ' . $spam . ' ' . implode(', ', (array) ($record['spam_reasons'] ?? [])),
        '',
        (string) ($record['message'] ?? ''),
        '',
        (string) ($record['evidence'] ?? ''),
        '',
        notify_admin_url($record),
    ];
    $headers = [
        'From: AI Friendly <no-reply@aifriendly.fyi>',
        'Content-Type: text/plain; charset=UTF-8',
        'X-AI-Friendly-Event: form.submitted',
    ];
    $reply = trim((string) ($record['email'] ?? ''));
    if (filter_var($reply, FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . preg_replace('/[\r\n]+/', '', $reply);
    }
    return @mail($to, mb_encode_mimeheader($subject, 'UTF-8'), implode("\n", $lines), implode("\r\n", $headers));
}

function notify_new_record(array $record): void
{
    $cfg = notify_config();
    $any = false;
    if ($cfg['webhook'] !== '') {
        $ok = notify_send_webhook($cfg['webhook'], $record, $cfg['secret']);
        notify_log('webhook', $ok ? 'sent' : 'failed', $record);
        $any = $any || $ok;
    }
    if ($cfg['email'] !== '') {
        $ok = notify_send_email($cfg['email'], $record);
        notify_log('email', $ok ? 'sent' : 'failed', $record);
        $any = $any || $ok;
    }
    if (!$any && $cfg['webhook'] === '' && $cfg['email'] === '') {
        notify_log('local', 'unconfigured', $record);
    }
}
