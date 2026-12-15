<?php
declare(strict_types=1);

/**
 * Dependency-free unit checks. Run: php tests/unit.php
 * Uses a temporary AF_ROOT; never touches the live .data directory.
 */

$root = sys_get_temp_dir() . '/af-unit-' . bin2hex(random_bytes(4));
define('AF_ROOT', $root);
@mkdir($root, 0750, true);

require __DIR__ . '/../api/lib.php';
require __DIR__ . '/../app/lib/store.php';
require __DIR__ . '/../app/lib/inbox.php';
require __DIR__ . '/../app/lib/admin_auth.php';

$failures = 0;
$checks = 0;

function assert_true(bool $ok, string $label): void
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function throws(callable $fn): bool
{
    try {
        $fn();
        return false;
    } catch (Throwable $e) {
        return true;
    }
}

function same_keys(array $a, array $b, string $prefix = '', array &$missing = []): void
{
    foreach ($a as $k => $v) {
        $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (!array_key_exists($k, $b)) {
            $missing[] = 'missing in second: ' . $path;
            continue;
        }
        if (is_array($v) && is_array($b[$k])) {
            same_keys($v, $b[$k], $path, $missing);
        }
    }
    foreach ($b as $k => $v) {
        $path = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (!array_key_exists($k, $a)) {
            $missing[] = 'missing in first: ' . $path;
        }
    }
}

/* TOTP RFC 6238 test vector: secret 12345678901234567890, step 1 = 59s. */
$secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
assert_true(admin_totp_code($secret, 1) === '287082', 'TOTP RFC vector');

/* Scanner URL guard. */
assert_true(throws(fn() => validate_url('http://127.0.0.1/')), 'reject IPv4 loopback');
assert_true(throws(fn() => validate_url('http://169.254.169.254/latest/meta-data')), 'reject link-local metadata');
assert_true(throws(fn() => validate_url('http://10.0.0.1/')), 'reject private IPv4');
assert_true(throws(fn() => validate_url('ftp://example.com/')), 'reject non-http scheme');
assert_true(throws(fn() => validate_url('https://example.com:8443/')), 'reject non-80/443 port');
assert_true((validate_url('https://example.com/path')['host'] ?? '') === 'example.com', 'accept public URL');

/* Spam scoring marks a repeated price message without discarding it. */
$recent = [
    ['id' => 'a', 'name' => 'Repeat Bot', 'email' => 'bot@example.com', 'ip_hash' => 'x', 'message' => 'price?'],
    ['id' => 'b', 'name' => 'Repeat Bot', 'email' => 'bot@example.com', 'ip_hash' => 'x', 'message' => 'price?'],
    ['id' => 'c', 'name' => 'Repeat Bot', 'email' => 'bot@example.com', 'ip_hash' => 'x', 'message' => 'price?'],
];
$spam = spam_assess([
    'id' => 'new', 'created_at' => gmdate('c'), 'type' => 'contact', 'lang' => 'en',
    'name' => 'Repeat Bot', 'email' => 'bot@example.com', 'subject' => 'Price',
    'message' => 'I wanted to know your price', 'evidence' => '', 'url' => '', 'ip_hash' => 'x',
], $recent);
assert_true($spam['is_spam'] === true, 'spam: repeated price message is marked');
assert_true(in_array('keyword:price', $spam['reasons'], true), 'spam: reason recorded');

/* IP hashes are HMACs, stable per key, and not the raw address. */
$h1 = form_ip_hash('form');
$h2 = form_ip_hash('form');
assert_true($h1 === $h2 && strlen($h1) === 64, 'IP HMAC stable');
assert_true(!str_contains($h1, '0.0.0.0') && !str_contains($h1, '127.0.0.1'), 'IP HMAC hides raw address');

/* Retention scrub removes old IP/UA but keeps the record. */
$record = inbox_append([
    'created_at' => gmdate('c', time() - 45 * 86400),
    'type' => 'contact', 'name' => 'Old Record', 'email' => 'old@example.com',
    'subject' => 'Old', 'url' => '', 'message' => 'old', 'evidence' => '',
    'ip_hash' => 'old-hash', 'ua' => 'old-agent', 'spam' => false,
    'spam_score' => 0, 'spam_reasons' => [],
]);
inbox_scrub_pii(30);
$old = inbox_find((string) $record['id']);
assert_true($old !== null && !isset($old['ip_hash']) && !isset($old['ua']), 'scrub removes old IP/UA');
assert_true(($old['name'] ?? '') === 'Old Record', 'scrub keeps the record');

/* Password changes keep the current session and remove the others. */
$sessions = af_data_path('admin/sessions', 0700);
file_put_contents($sessions . '/sess_keep', 'x');
file_put_contents($sessions . '/sess_other', 'x');
admin_clear_sessions('keep');
assert_true(is_file($sessions . '/sess_keep'), 'session clear keeps current');
assert_true(!is_file($sessions . '/sess_other'), 'session clear removes others');

/* Encrypted backup round-trip. */
$backup = inbox_backup($root . '/backups-test', 30);
assert_true(is_file($backup['path']) && file_get_contents($backup['path'], false, null, 0, 5) === 'AFBK1', 'backup magic');
$restored = inbox_restore($backup['path']);
assert_true(count($restored['records'] ?? []) === 1, 'backup restores one record');
assert_true(strlen($backup['fingerprint']) === 16, 'backup key fingerprint');

/* EN/ZH key parity. */
$en = require __DIR__ . '/../app/lang/en.php';
$zh = require __DIR__ . '/../app/lang/zh.php';
$missing = [];
same_keys($en, $zh, '', $missing);
assert_true($missing === [], 'EN/ZH UI key parity');

$enLegal = require __DIR__ . '/../app/lang/en-legal.php';
$zhLegal = require __DIR__ . '/../app/lang/zh-legal.php';
$missingLegal = [];
same_keys($enLegal, $zhLegal, '', $missingLegal);
assert_true($missingLegal === [], 'EN/ZH legal key parity');

/* Cleanup the temporary test root. */
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $item) {
    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
}
@rmdir($root);

if ($failures > 0) {
    fwrite(STDERR, "{$failures} of {$checks} checks failed.\n");
    exit(1);
}
echo "OK: {$checks} unit checks passed.\n";
