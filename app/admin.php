<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/lib.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/inbox.php';
require_once __DIR__ . '/lib/metrics.php';
require_once __DIR__ . '/lib/admin_auth.php';

$cfg = admin_config_load();
if (!$cfg || !admin_ip_allowed($cfg)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found.\n";
    exit;
}

$ADMIN_PATH = (string) $cfg['admin_path'];
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.gc_maxlifetime', '28800');
session_name('af_admin_console');
session_save_path(af_data_path('admin/sessions', 0700));
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $ADMIN_PATH,
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();

if (!empty($_SESSION['auth']) && time() - (int) ($_SESSION['last'] ?? 0) > 28800) {
    $_SESSION = [];
    session_destroy();
    session_start();
}
if (!empty($_SESSION['auth'])) {
    $_SESSION['last'] = time();
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function admin_h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function admin_url(string $page = 'inbox', array $params = []): string
{
    global $ADMIN_PATH;
    $params = array_merge(['page' => $page], $params);
    return $ADMIN_PATH . '?' . http_build_query($params);
}

function admin_csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . admin_h($_SESSION['csrf'] ?? '') . '">';
}

function admin_csrf_ok(): bool
{
    return hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''));
}

function admin_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function admin_flash_take(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}

function admin_redirect(string $page = 'inbox', array $params = []): never
{
    header('Location: ' . admin_url($page, $params));
    exit;
}

$do = (string) ($_POST['do'] ?? '');
$flash = admin_flash_take();
$error = '';
$authenticated = !empty($_SESSION['auth']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($do === 'login') {
        // Login is intentionally not CSRF-gated. The password (and optional
        // TOTP) is the credential; an expired/stale session must never block a
        // legitimate sign-in with an unexplained "form expired" page.
        if ($authenticated) {
            admin_redirect();
        }
        if (!rate_limit('admin-login', 5, 900, true)) {
            admin_audit('login_rate_limited');
            $error = 'Too many attempts. Try again in a few minutes.';
        } else {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $code = (string) ($_POST['totp'] ?? '');
            $okUser = hash_equals((string) $cfg['username'], $username);
            $okPassword = password_verify($password, (string) $cfg['password_hash']);
            $okTotp = empty($cfg['totp_enabled']) || admin_totp_verify((string) $cfg['totp_secret'], $code);
            if ($okUser && $okPassword && $okTotp) {
                session_regenerate_id(true);
                $_SESSION['auth'] = true;
                $_SESSION['last'] = time();
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                admin_audit('login_success');
                admin_flash('ok', 'Signed in.');
                admin_redirect();
            }
            admin_audit('login_failed', '', ['user' => $okUser, 'password' => $okPassword, 'totp' => $okTotp]);
            $error = 'Username, password or code is incorrect.';
        }
    } elseif (!$authenticated) {
        $error = 'Your session expired. Sign in again.';
    } elseif (!admin_csrf_ok()) {
        $error = 'That form expired. Reload the page and try again.';
    } elseif ($do === 'logout') {
        admin_audit('logout');
        $_SESSION = [];
        session_destroy();
        header('Location: ' . $ADMIN_PATH);
        exit;
    } else {
        $id = (string) ($_POST['id'] ?? '');
        try {
            if ($do === 'enable2fa') {
                $code = (string) ($_POST['totp'] ?? '');
                if (!admin_totp_verify((string) $cfg['totp_secret'], $code)) {
                    throw new RuntimeException('That authenticator code is not valid. Try the current 6-digit code.');
                }
                $cfg['totp_enabled'] = true;
                if (!admin_config_save($cfg)) {
                    throw new RuntimeException('Cannot save the security settings.');
                }
                admin_audit('2fa_enabled');
                admin_flash('ok', 'Two-factor authentication is now on.');
                admin_redirect('security');
            }
            if ($do === 'disable2fa') {
                $password = (string) ($_POST['password'] ?? '');
                if (!password_verify($password, (string) $cfg['password_hash'])) {
                    throw new RuntimeException('Password is incorrect.');
                }
                $cfg['totp_enabled'] = false;
                if (!admin_config_save($cfg)) {
                    throw new RuntimeException('Cannot save the security settings.');
                }
                admin_audit('2fa_disabled');
                admin_flash('ok', 'Two-factor authentication is now off.');
                admin_redirect('security');
            }
            if ($do === 'password') {
                $current = (string) ($_POST['current'] ?? '');
                $new = (string) ($_POST['new'] ?? '');
                $again = (string) ($_POST['again'] ?? '');
                if (!password_verify($current, (string) $cfg['password_hash'])) {
                    throw new RuntimeException('Current password is incorrect.');
                }
                if ($new !== $again) {
                    throw new RuntimeException('The new passwords do not match.');
                }
                if (strlen($new) < 12) {
                    throw new RuntimeException('Use at least 12 characters.');
                }
                $cfg['password_hash'] = password_hash($new, PASSWORD_DEFAULT);
                if (!admin_config_save($cfg)) {
                    throw new RuntimeException('Cannot save the new password.');
                }
                // Keep this session, invalidate every other operator session.
                admin_clear_sessions(session_id());
                @unlink(af_data_path('admin', 0700) . '/INITIAL-CREDENTIALS.txt');
                session_regenerate_id(true);
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                admin_audit('password_changed');
                admin_flash('ok', 'Password updated. Other sessions were signed out.');
                admin_redirect('security');
            }
            if ($do === 'status') {
                $status = (string) ($_POST['status'] ?? '');
                $note = (string) ($_POST['note'] ?? '');
                if (!inbox_find($id)) {
                    throw new RuntimeException('Record not found.');
                }
                if (!inbox_status_set($id, $status, $note, 'admin')) {
                    throw new RuntimeException('Could not update the record.');
                }
                admin_audit('status', $id, ['status' => $status]);
                admin_flash('ok', 'Status updated to ' . $status . '.');
                admin_redirect('record', ['id' => $id]);
            }
            if ($do === 'block') {
                $type = (string) ($_POST['type'] ?? '');
                $value = (string) ($_POST['value'] ?? '');
                if (!blocklist_add($type, $value, 'Added from a record.', 'admin')) {
                    throw new RuntimeException('Could not update the blocklist.');
                }
                admin_audit('blocklist_add', $id, ['type' => $type, 'value' => $value]);
                admin_flash('ok', 'Blocklisted ' . $type . '.');
                admin_redirect('record', ['id' => $id]);
            }
            if ($do === 'unblock') {
                if (!blocklist_remove($id)) {
                    throw new RuntimeException('Entry not found.');
                }
                admin_audit('blocklist_remove', $id);
                admin_flash('ok', 'Blocklist entry removed.');
                admin_redirect('blocklist');
            }
            if ($do === 'purge') {
                if (($_POST['confirm'] ?? '') !== 'yes') {
                    throw new RuntimeException('Tick the confirmation box first.');
                }
                if (!inbox_delete($id, true)) {
                    throw new RuntimeException('Record not found.');
                }
                admin_audit('purge', $id);
                admin_flash('ok', 'Record permanently deleted.');
                admin_redirect();
            }
            throw new RuntimeException('Unknown action.');
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}

$initialCredsFile = af_data_path('admin', 0700) . '/INITIAL-CREDENTIALS.txt';
$initialCredsExists = is_file($initialCredsFile);
$notifyCfg = af_read_json(admin_config_file(), []);
$notifyMissing = trim((string) ($notifyCfg['notify_email'] ?? '')) === ''
    && trim((string) ($notifyCfg['notify_webhook'] ?? '')) === '';

if (!$authenticated) {
    $cssV = substr(hash('sha256', (string) @filemtime(dirname(__DIR__) . '/assets/css/admin.css')), 0, 8);
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>AI Friendly · operator sign in</title>
<link rel="stylesheet" href="/assets/css/admin.css?v=<?= admin_h($cssV) ?>">
</head>
<body class="admin admin--login">
<main class="admin-login">
<p class="admin-kicker">AI Friendly · private operations</p>
<h1>Sign in</h1>
<?php if ($flash): ?><p class="admin-flash admin-flash--<?= admin_h($flash['type']) ?>"><?= admin_h($flash['message']) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="admin-flash admin-flash--error"><?= admin_h($error) ?></p><?php endif; ?>
<form method="post" class="admin-form" autocomplete="on">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="login">
<label>Username<input type="text" name="username" value="<?= admin_h($cfg['username']) ?>" required autocomplete="username"></label>
<label>Password<input type="password" name="password" required autocomplete="current-password"></label>
<?php if (!empty($cfg['totp_enabled'])): ?>
<label>Authenticator code<input type="text" name="totp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label>
<?php endif; ?>
<button type="submit" class="admin-btn admin-btn--primary">Sign in</button>
</form>
<p class="admin-muted">2FA is <?= !empty($cfg['totp_enabled']) ? 'on' : 'off' ?> for this account. You can change it after signing in.</p>
</main>
</body>
</html><?php
    exit;
}

$statuses = inbox_status_all();
$records = inbox_read_all();
foreach ($records as &$record) {
    $record['status'] = (string) ($statuses[$record['id']]['status'] ?? 'new');
}
unset($record);

$page = (string) ($_GET['page'] ?? 'inbox');
$allowedPages = ['inbox', 'verify', 'gallery', 'scan', 'blocklist', 'record', 'security'];
if (!in_array($page, $allowedPages, true)) {
    $page = 'inbox';
}
$pageTitle = [
    'inbox' => 'Inbox',
    'verify' => 'Verification queue',
    'gallery' => 'Gallery queue',
    'scan' => 'Scan health',
    'blocklist' => 'Blocklist',
    'record' => 'Record',
    'security' => 'Security',
][$page];

$typeFilter = (string) ($_GET['type'] ?? '');
$statusFilter = (string) ($_GET['status'] ?? '');
$spamOnly = isset($_GET['spam']);
$filtered = [];
foreach ($records as $record) {
    if (in_array($page, ['verify', 'gallery'], true)) {
        $record['type'] = $record['type'] ?? 'contact';
        if ($record['type'] !== ($page === 'verify' ? 'verify' : 'gallery')) {
            continue;
        }
        if (!empty($record['spam']) && $statusFilter !== 'spam') {
            continue;
        }
    }
    if ($typeFilter !== '' && ($record['type'] ?? '') !== $typeFilter) {
        continue;
    }
    if ($statusFilter !== '' && ($record['status'] ?? 'new') !== $statusFilter) {
        continue;
    }
    if ($spamOnly && empty($record['spam'])) {
        continue;
    }
    $filtered[] = $record;
}
$perPage = 35;
$total = count($filtered);
$pages = max(1, (int) ceil($total / $perPage));
$pageNum = max(1, min($pages, (int) ($_GET['p'] ?? 1)));
$slice = array_slice($filtered, ($pageNum - 1) * $perPage, $perPage);
$stats = inbox_stats();
$cssV = substr(hash('sha256', (string) @filemtime(dirname(__DIR__) . '/assets/css/admin.css')), 0, 8);
$queryBase = ['page' => $page];
if ($typeFilter !== '') {
    $queryBase['type'] = $typeFilter;
}
if ($statusFilter !== '') {
    $queryBase['status'] = $statusFilter;
}
if ($spamOnly) {
    $queryBase['spam'] = '1';
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>AI Friendly · <?= admin_h($pageTitle) ?></title>
<link rel="stylesheet" href="/assets/css/admin.css?v=<?= admin_h($cssV) ?>">
</head>
<body class="admin">
<header class="admin-top">
<a class="admin-brand" href="<?= admin_h(admin_url()) ?>">AI Friendly <span>ops</span></a>
<nav class="admin-nav" aria-label="Operator sections">
<a href="<?= admin_h(admin_url('inbox')) ?>"<?= $page === 'inbox' ? ' aria-current="page"' : '' ?>>Inbox <b><?= (int) $stats['unread'] ?></b></a>
<a href="<?= admin_h(admin_url('verify')) ?>"<?= $page === 'verify' ? ' aria-current="page"' : '' ?>>Verify</a>
<a href="<?= admin_h(admin_url('gallery')) ?>"<?= $page === 'gallery' ? ' aria-current="page"' : '' ?>>Gallery</a>
<a href="<?= admin_h(admin_url('scan')) ?>"<?= $page === 'scan' ? ' aria-current="page"' : '' ?>>Scan health</a>
<a href="<?= admin_h(admin_url('blocklist')) ?>"<?= $page === 'blocklist' ? ' aria-current="page"' : '' ?>>Blocklist</a>
<a href="<?= admin_h(admin_url('security')) ?>"<?= $page === 'security' ? ' aria-current="page"' : '' ?>>Security</a>
</nav>
<form method="post" class="admin-logout">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="logout">
<button type="submit">Sign out</button>
</form>
</header>
<main class="admin-wrap">
<?php if ($initialCredsExists): ?><p class="admin-flash admin-flash--error">The one-time credentials file still exists. Once you have saved the password in a manager and enabled 2FA if you want it, delete it: <code>sudo rm /www/aifriendly/.data/admin/INITIAL-CREDENTIALS.txt</code></p><?php endif; ?>
<?php if ($notifyMissing): ?><p class="admin-flash admin-flash--warn">No form notification channel is configured. New submissions are visible here but nobody is alerted outside the console. Set one with <code>sudo -u www php bin/admin notify --email=you@example.com</code> or <code>--webhook=https://…</code>.</p><?php endif; ?>
<?php if ($flash): ?><p class="admin-flash admin-flash--<?= admin_h($flash['type']) ?>"><?= admin_h($flash['message']) ?></p><?php endif; ?>
<?php if ($error !== ''): ?><p class="admin-flash admin-flash--error"><?= admin_h($error) ?></p><?php endif; ?>

<?php if ($page === 'record'): ?>
<?php
$id = (string) ($_GET['id'] ?? '');
$record = null;
foreach ($records as $row) {
    if (hash_equals((string) $row['id'], $id)) {
        $record = $row;
        break;
    }
}
if (!$record):
?>
<h1>Record not found</h1>
<p><a class="admin-link" href="<?= admin_h(admin_url()) ?>">Back to inbox</a></p>
<?php else: ?>
<p class="admin-back"><a href="<?= admin_h(admin_url()) ?>">← Inbox</a></p>
<h1><?= admin_h($record['type'] ?? 'contact') ?> · <?= admin_h($record['subject'] ?? 'No subject') ?></h1>
<p class="admin-meta"><?= admin_h($record['created_at'] ?? '') ?> · ID <?= admin_h($record['id']) ?> · <span class="badge st-<?= admin_h($record['status']) ?>"><?= admin_h($record['status']) ?></span>
<?php if (!empty($record['spam'])): ?><span class="badge badge--spam">spam <?= (int) ($record['spam_score'] ?? 0) ?></span><?php endif; ?></p>
<div class="admin-grid">
<section class="admin-panel">
<h2>Submission</h2>
<dl class="admin-dl">
<dt>Name</dt><dd><?= admin_h($record['name'] ?? '') ?></dd>
<dt>Email</dt><dd><a href="mailto:<?= admin_h($record['email'] ?? '') ?>"><?= admin_h($record['email'] ?? '') ?></a></dd>
<dt>URL</dt><dd><?= admin_h($record['url'] ?? '') ?></dd>
<?php if (($record['type'] ?? '') === 'verify'): ?><dt>Level claimed</dt><dd><?= admin_h($record['level'] ?? '—') ?></dd><?php endif; ?>
<dt>Message</dt><dd class="admin-pre"><?= nl2br(admin_h($record['message'] ?? '')) ?></dd>
<dt>Evidence</dt><dd class="admin-pre"><?= nl2br(admin_h($record['evidence'] ?? '')) ?></dd>
<?php if (!empty($record['spam_reasons'])): ?><dt>Spam reasons</dt><dd><?= admin_h(implode(', ', (array) $record['spam_reasons'])) ?></dd><?php endif; ?>
</dl>
</section>
<section class="admin-panel">
<h2>Status</h2>
<form method="post" class="admin-form">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="status">
<input type="hidden" name="id" value="<?= admin_h($record['id']) ?>">
<label>Status<select name="status">
<?php foreach (inbox_statuses() as $st): ?><option value="<?= admin_h($st) ?>"<?= $record['status'] === $st ? ' selected' : '' ?>><?= admin_h($st) ?></option><?php endforeach; ?>
</select></label>
<label>Note<textarea name="note" rows="3"><?= admin_h($statuses[$record['id']]['note'] ?? '') ?></textarea></label>
<button class="admin-btn admin-btn--primary" type="submit">Save status</button>
</form>
<h2>Blocklist</h2>
<div class="admin-inline">
<form method="post"><?= admin_csrf() ?><input type="hidden" name="do" value="block"><input type="hidden" name="id" value="<?= admin_h($record['id']) ?>"><input type="hidden" name="type" value="email"><input type="hidden" name="value" value="<?= admin_h($record['email'] ?? '') ?>"><button class="admin-btn" type="submit">Block email</button></form>
<form method="post"><?= admin_csrf() ?><input type="hidden" name="do" value="block"><input type="hidden" name="id" value="<?= admin_h($record['id']) ?>"><input type="hidden" name="type" value="domain"><input type="hidden" name="value" value="<?= admin_h(inbox_domain((string) ($record['email'] ?? ''))) ?>"><button class="admin-btn" type="submit">Block domain</button></form>
<form method="post"><?= admin_csrf() ?><input type="hidden" name="do" value="block"><input type="hidden" name="id" value="<?= admin_h($record['id']) ?>"><input type="hidden" name="type" value="ip_hash"><input type="hidden" name="value" value="<?= admin_h($record['ip_hash'] ?? '') ?>"><button class="admin-btn" type="submit">Block IP hash</button></form>
</div>
<h2>Delete</h2>
<form method="post" class="admin-form admin-danger">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="purge">
<input type="hidden" name="id" value="<?= admin_h($record['id']) ?>">
<label class="admin-check"><input type="checkbox" name="confirm" value="yes" required> I understand this permanently removes the record.</label>
<button class="admin-btn admin-btn--danger" type="submit">Permanently delete</button>
</form>
</section>
</div>
<p class="admin-muted">Deleted records remain in encrypted backups until the backup retention window expires.</p>
<?php endif; ?>

<?php elseif ($page === 'scan'): ?>
<h1>Scan health</h1>
<p class="admin-lede">Aggregate operational data only. No visitor identifiers, IP addresses or scanned URLs are stored.</p>
<?php
$daily = metrics_daily(14);
$totals = ['scans' => 0, 'ok' => 0, 'cache' => 0, 'forms' => 0];
foreach ($daily as $d) {
    $totals['scans'] += (int) ($d['scans'] ?? 0);
    $totals['ok'] += (int) ($d['ok'] ?? 0);
    $totals['cache'] += (int) ($d['cache'] ?? 0);
    $totals['forms'] += array_sum((array) ($d['forms'] ?? []));
}
?>
<div class="admin-cards">
<div class="admin-card"><span>Scans · 14d</span><strong><?= $totals['scans'] ?></strong></div>
<div class="admin-card"><span>Success</span><strong><?= $totals['scans'] ? (int) round($totals['ok'] / $totals['scans'] * 100) : 0 ?>%</strong></div>
<div class="admin-card"><span>Cache hits</span><strong><?= $totals['cache'] ?></strong></div>
<div class="admin-card"><span>Forms · 14d</span><strong><?= $totals['forms'] ?></strong></div>
</div>
<div class="admin-tablewrap">
<table class="admin-table">
<thead><tr><th>Date</th><th>Scans</th><th>OK</th><th>Errors</th><th>Cache</th><th>p95</th><th>Forms</th><th>Spam</th></tr></thead>
<tbody>
<?php if (!$daily): ?><tr><td colspan="8">No metrics yet. Run <code>bin/metrics aggregate</code> after the first scan.</td></tr><?php endif; ?>
<?php foreach ($daily as $d): ?>
<tr><td><?= admin_h($d['d'] ?? '') ?></td><td><?= (int) ($d['scans'] ?? 0) ?></td><td><?= (int) ($d['ok'] ?? 0) ?></td><td><?= (int) ($d['errors'] ?? 0) ?></td><td><?= (int) ($d['cache'] ?? 0) ?></td><td><?= (int) ($d['p95_ms'] ?? 0) ?> ms</td><td><?= array_sum((array) ($d['forms'] ?? [])) ?></td><td><?= (int) ($d['spam'] ?? 0) ?></td></tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php
$topAgg = [];
foreach ($daily as $d) {
    foreach ((array) ($d['top_404'] ?? []) as $row404) {
        $p404 = (string) ($row404['path'] ?? '');
        if ($p404 !== '') {
            $topAgg[$p404] = ($topAgg[$p404] ?? 0) + (int) ($row404['count'] ?? 0);
        }
    }
}
arsort($topAgg, SORT_NUMERIC);
$top404 = [];
foreach (array_slice($topAgg, 0, 20, true) as $p404 => $n404) {
    $top404[] = ['path' => $p404, 'count' => $n404];
}
?>
<h2>Top 404 paths · last 14 days</h2>
<div class="admin-tablewrap">
<table class="admin-table">
<thead><tr><th>Path</th><th>Hits</th></tr></thead>
<tbody>
<?php if (!$top404): ?><tr><td colspan="2">No 404s recorded.</td></tr><?php endif; ?>
<?php foreach ($top404 as $row): ?><tr><td><code><?= admin_h($row['path'] ?? '') ?></code></td><td><?= (int) ($row['count'] ?? 0) ?></td></tr><?php endforeach; ?>
</tbody>
</table>
</div>

<?php elseif ($page === 'blocklist'): ?>
<h1>Blocklist</h1>
<p class="admin-lede">Matches are still stored and marked as spam; nothing is silently discarded.</p>
<form method="post" class="admin-form admin-form--inline">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="block">
<label>Type<select name="type"><option value="email">Email</option><option value="domain">Domain</option><option value="ip_hash">IP hash</option></select></label>
<label>Value<input type="text" name="value" required></label>
<button class="admin-btn admin-btn--primary" type="submit">Add entry</button>
</form>
<div class="admin-tablewrap">
<table class="admin-table">
<thead><tr><th>Type</th><th>Value</th><th>Note</th><th>Added</th><th></th></tr></thead>
<tbody>
<?php $blocks = blocklist_all(); ?>
<?php if (!$blocks): ?><tr><td colspan="5">No blocklist entries.</td></tr><?php endif; ?>
<?php foreach ($blocks as $b): ?>
<tr><td><?= admin_h($b['type'] ?? '') ?></td><td><code><?= admin_h($b['value'] ?? '') ?></code></td><td><?= admin_h($b['note'] ?? '') ?></td><td><?= admin_h($b['created_at'] ?? '') ?></td>
<td><form method="post"><?= admin_csrf() ?><input type="hidden" name="do" value="unblock"><input type="hidden" name="id" value="<?= admin_h($b['id'] ?? '') ?>"><button class="admin-btn admin-btn--small" type="submit">Remove</button></form></td></tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<?php elseif ($page === 'security'): ?>
<h1>Security</h1>
<p class="admin-lede">Username <strong><?= admin_h($cfg['username']) ?></strong>. Two-factor authentication is <strong><?= !empty($cfg['totp_enabled']) ? 'on' : 'off' ?></strong>.</p>
<?php
$qrFile = admin_qr_file();
$qrB64 = is_file($qrFile) ? base64_encode((string) file_get_contents($qrFile)) : '';
$qrUri = admin_qr_uri((string) $cfg['totp_secret'], (string) $cfg['username']);
?>
<div class="admin-grid">
<section class="admin-panel">
<h2>Authenticator app</h2>
<p>Scan this code with Google Authenticator, 1Password, Authy or any TOTP app. The account label is <code>AI Friendly:<?= admin_h($cfg['username']) ?></code>.</p>
<?php if ($qrB64 !== ''): ?>
<div class="admin-qr"><img src="data:image/png;base64,<?= admin_h($qrB64) ?>" width="220" height="220" alt="Authenticator QR code"></div>
<?php else: ?>
<p class="admin-flash admin-flash--error">QR image is unavailable. Run <code>bin/admin qr</code>, or enter the secret manually.</p>
<?php endif; ?>
<details class="admin-details"><summary>Manual setup key</summary><p><code><?= admin_h($cfg['totp_secret']) ?></code></p><p class="admin-muted">Time-based, 6 digits, 30 seconds. URI: <code><?= admin_h($qrUri) ?></code></p></details>
<?php if (empty($cfg['totp_enabled'])): ?>
<form method="post" class="admin-form">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="enable2fa">
<label>Current 6-digit code<input type="text" name="totp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label>
<button class="admin-btn admin-btn--primary" type="submit">Enable 2FA</button>
</form>
<?php else: ?>
<form method="post" class="admin-form admin-danger">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="disable2fa">
<label>Password to disable 2FA<input type="password" name="password" required autocomplete="current-password"></label>
<button class="admin-btn admin-btn--danger" type="submit">Disable 2FA</button>
</form>
<?php endif; ?>
</section>
<section class="admin-panel">
<h2>Password</h2>
<form method="post" class="admin-form">
<?= admin_csrf() ?>
<input type="hidden" name="do" value="password">
<label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
<label>New password<input type="password" name="new" required minlength="12" autocomplete="new-password"></label>
<label>Repeat new password<input type="password" name="again" required minlength="12" autocomplete="new-password"></label>
<button class="admin-btn admin-btn--primary" type="submit">Update password</button>
</form>
</section>
</div>
<p class="admin-muted">Changing the password signs out other sessions. Disabling 2FA requires the current password.</p>

<?php else: ?>
<h1><?= admin_h($pageTitle) ?> <span class="admin-count"><?= $total ?></span></h1>
<?php if ($page === 'inbox'): ?>
<div class="admin-filters">
<a href="<?= admin_h(admin_url('inbox')) ?>"<?= $statusFilter === '' && !$spamOnly ? ' aria-current="page"' : '' ?>>All</a>
<a href="<?= admin_h(admin_url('inbox', ['status' => 'new'])) ?>"<?= $statusFilter === 'new' ? ' aria-current="page"' : '' ?>>New</a>
<a href="<?= admin_h(admin_url('inbox', ['spam' => 1])) ?>"<?= $spamOnly ? ' aria-current="page"' : '' ?>>Spam</a>
<a href="<?= admin_h(admin_url('inbox', ['type' => 'verify'])) ?>">Verify</a>
<a href="<?= admin_h(admin_url('inbox', ['type' => 'gallery'])) ?>">Gallery</a>
<a href="<?= admin_h(admin_url('inbox', ['status' => 'archived'])) ?>">Archived</a>
</div>
<?php else: ?>
<div class="admin-filters">
<a href="<?= admin_h(admin_url($page)) ?>"<?= $statusFilter === '' ? ' aria-current="page"' : '' ?>>All</a>
<a href="<?= admin_h(admin_url($page, ['status' => 'new'])) ?>"<?= $statusFilter === 'new' ? ' aria-current="page"' : '' ?>>New</a>
<a href="<?= admin_h(admin_url($page, ['status' => 'reviewing'])) ?>"<?= $statusFilter === 'reviewing' ? ' aria-current="page"' : '' ?>>Reviewing</a>
<a href="<?= admin_h(admin_url($page, ['status' => 'accepted'])) ?>"<?= $statusFilter === 'accepted' ? ' aria-current="page"' : '' ?>>Accepted</a>
<a href="<?= admin_h(admin_url($page, ['status' => 'rejected'])) ?>"<?= $statusFilter === 'rejected' ? ' aria-current="page"' : '' ?>>Rejected</a>
</div>
<?php endif; ?>
<div class="admin-tablewrap">
<table class="admin-table">
<thead><tr><th>Received</th><th>Type</th><th>Status</th><th>Spam</th><th>From</th><th>Subject</th><th></th></tr></thead>
<tbody>
<?php if (!$slice): ?><tr><td colspan="7">No records in this view.</td></tr><?php endif; ?>
<?php foreach ($slice as $row): ?>
<tr>
<td class="nowrap"><?= admin_h(substr((string) ($row['created_at'] ?? ''), 0, 16)) ?></td>
<td><?= admin_h($row['type'] ?? 'contact') ?></td>
<td><span class="badge st-<?= admin_h($row['status']) ?>"><?= admin_h($row['status']) ?></span></td>
<td><?php if (!empty($row['spam'])): ?><span class="badge badge--spam"><?= (int) ($row['spam_score'] ?? 0) ?></span><?php else: ?>—<?php endif; ?></td>
<td><strong><?= admin_h($row['name'] ?? '') ?></strong><br><span class="admin-muted"><?= admin_h($row['email'] ?? '') ?></span></td>
<td><?= admin_h(mb_strimwidth((string) ($row['subject'] ?? $row['message'] ?? ''), 0, 90, '…')) ?></td>
<td><a class="admin-link" href="<?= admin_h(admin_url('record', ['id' => $row['id']])) ?>">Open</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php if ($pages > 1): ?>
<nav class="admin-pager" aria-label="Pages">
<?php for ($i = 1; $i <= $pages; $i++): ?>
<a href="<?= admin_h(admin_url($page, $queryBase + ['p' => $i])) ?>"<?= $i === $pageNum ? ' aria-current="page"' : '' ?>><?= $i ?></a>
<?php endfor; ?>
</nav>
<?php endif; ?>
<?php endif; ?>

<h2>Recent operator actions</h2>
<div class="admin-tablewrap">
<table class="admin-table">
<thead><tr><th>When</th><th>Action</th><th>Target</th></tr></thead>
<tbody>
<?php $audit = admin_recent_audit(10); ?>
<?php if (!$audit): ?><tr><td colspan="3">No actions yet.</td></tr><?php endif; ?>
<?php foreach ($audit as $a): ?><tr><td class="nowrap"><?= admin_h(substr((string) ($a['at'] ?? ''), 0, 19)) ?></td><td><?= admin_h($a['action'] ?? '') ?></td><td><code><?= admin_h($a['target'] ?? '') ?></code></td></tr><?php endforeach; ?>
</tbody>
</table>
</div>
<p class="admin-muted">Admin sessions use a Secure, HttpOnly, SameSite=Strict cookie. This cookie is never set for public visitors.</p>
</main>
</body>
</html>
