<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
require __DIR__ . '/../app/lib/inbox.php';
require __DIR__ . '/../app/lib/notify.php';

$lang = (($_POST['lang'] ?? 'en') === 'zh') ? 'zh' : 'en';
$msg = [
    'en' => [
        'method' => 'Use POST.', 'rate' => 'Too many messages from this connection. Try again later.',
        'type' => 'Unknown form type.', 'name' => 'Add your name.', 'email' => 'Add a valid email address.',
        'url' => 'The URL should start with http:// or https://.', 'message' => 'Add a message.',
        'verify' => 'Add the service URL and at least one evidence link.', 'gallery' => 'Add the URL and a sentence about the placement.',
        'store' => 'The message could not be stored. Try again later.', 'thanks' => 'Thank you. A human will read this.',
        'received' => 'Application received. We aim to reply within ten business days.',
        'placement' => 'Placement received. We will take a look and reply if it is a fit.',
    ],
    'zh' => [
        'method' => '请使用 POST。', 'rate' => '这个连接发送太频繁，请稍后再试。',
        'type' => '未知的表单类型。', 'name' => '请填写姓名。', 'email' => '请填写有效的邮箱地址。',
        'url' => 'URL 需要以 http:// 或 https:// 开头。', 'message' => '请填写留言。',
        'verify' => '请填写服务 URL，并至少提供一条证据链接。', 'gallery' => '请填写 URL，并用一句话描述放置场景。',
        'store' => '消息保存失败，请稍后再试。', 'thanks' => '谢谢，我们会有人阅读。',
        'received' => '申请已收到。我们目标在十个工作日内回复。',
        'placement' => '放置示例已收到。如果合适，我们会回复。',
    ],
];
$m = $msg[$lang];
$cssV = substr(hash('sha256', (string) @filemtime(__DIR__ . '/../assets/css/site.css')), 0, 8);
$wantsJson = str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
$back = $lang === 'zh' ? '/zh/' : '/';
$backLabel = $lang === 'zh' ? '返回 AI Friendly' : 'Back to AI Friendly';

function form_page(int $status, bool $ok, string $message, string $lang, string $back, string $backLabel, string $cssV): void
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $title = $lang === 'zh' ? ($ok ? '已完成' : '出错了') : ($ok ? 'Done' : 'Something went wrong');
    $label = $lang === 'zh' ? 'AI Friendly' : 'AI Friendly';
    $html = '<!doctype html><html lang="' . ($lang === 'zh' ? 'zh-Hans' : 'en') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $label . ' — ' . $title . '</title><link rel="stylesheet" href="/assets/css/site.css?v=' . $cssV . '"></head><body class="api-result"><main class="wrap"><p class="eyebrow"><span class="spectrum-dot" aria-hidden="true"></span>' . $label . '</p><h1 class="h2">' . $title . '</h1><p class="lede">' . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p><a class="btn btn--primary" href="' . $back . '">' . $backLabel . '</a></main></body></html>';
    echo $html;
    exit;
}

function form_fail(int $status, string $message): void
{
    global $wantsJson, $lang, $back, $backLabel, $cssV;
    if ($wantsJson) {
        json_out($status, ['ok' => false, 'error' => $message]);
    }
    form_page($status, false, $message, $lang, $back, $backLabel, $cssV);
}

function form_ok(string $message): void
{
    global $wantsJson, $lang, $back, $backLabel, $cssV;
    if ($wantsJson) {
        json_out(200, ['ok' => true, 'message' => $message]);
    }
    form_page(200, true, $message, $lang, $back, $backLabel, $cssV);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    form_fail(405, $m['method']);
}
// Same-origin check: the posting page must be this site. Closes cross-site
// form abuse without needing a session or token (the site keeps no cookies).
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$referer = $_SERVER['HTTP_REFERER'] ?? '';
$allowedHost = 'https://aifriendly.fyi';
if ($origin !== '') {
    if (rtrim($origin, '/') !== $allowedHost) {
        form_fail(403, $m['method']);
    }
} elseif ($referer !== '' && !str_starts_with($referer, $allowedHost . '/')) {
    form_fail(403, $m['method']);
}
if (!rate_limit('form', FORM_LIMIT, 3600, true)) {
    header('Retry-After: 600');
    form_fail(429, $m['rate']);
}

$type = trim((string) ($_POST['type'] ?? 'contact'));
if (!in_array($type, ['contact', 'verify', 'gallery'], true)) {
    form_fail(400, $m['type']);
}
$back = $lang === 'zh'
    ? ($type === 'gallery' ? '/zh/gallery/#submit' : ($type === 'verify' ? '/zh/verify/#apply' : '/zh/about/#contact'))
    : ($type === 'gallery' ? '/gallery/#submit' : ($type === 'verify' ? '/verify/#apply' : '/about/#contact'));

// Honeypot: accept silently, store nothing.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    form_ok($m['thanks']);
}

$clean = static function (string $key, int $max): string {
    $v = (string) ($_POST[$key] ?? '');
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    return mb_substr(trim($v), 0, $max);
};

$name = $clean('name', 120);
$email = $clean('email', 200);
$subject = $clean('subject', 200);
$url = $clean('url', 300);
$level = $clean('level', 120);
$message = $clean('message', 5000);
$evidence = $clean('evidence', 5000);

if ($name === '') {
    form_fail(422, $m['name']);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    form_fail(422, $m['email']);
}
if ($url !== '' && !preg_match('#^https?://#i', $url)) {
    form_fail(422, $m['url']);
}
if ($type === 'contact' && $message === '') {
    form_fail(422, $m['message']);
}
if ($type === 'verify' && ($url === '' || $evidence === '')) {
    form_fail(422, $m['verify']);
}
if ($type === 'gallery' && ($url === '' || $message === '')) {
    form_fail(422, $m['gallery']);
}

$record = [
    'id' => bin2hex(random_bytes(8)),
    'created_at' => gmdate('c'),
    'type' => $type,
    'lang' => $lang,
    'name' => $name,
    'email' => $email,
    'subject' => $subject,
    'url' => $url,
    'level' => $type === 'verify' ? $level : '',
    'message' => $message,
    'evidence' => $evidence,
    'ip_hash' => form_ip_hash('form'),
    'ua' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 240),
];

$spam = spam_assess($record, inbox_recent(30, $record['id']));
$record['spam_score'] = $spam['score'];
$record['spam_reasons'] = $spam['reasons'];
$record['spam'] = $spam['is_spam'];

try {
    $record = inbox_append($record);
} catch (Throwable $e) {
    error_log('inbox append failed: ' . $e->getMessage());
    form_fail(500, $m['store']);
}
if (!empty($record['spam'])) {
    inbox_status_set((string) $record['id'], 'spam', 'Auto-marked by the spam filter.', 'filter');
}
try {
    notify_new_record($record);
} catch (Throwable $e) {
    error_log('notification failed: ' . $e->getMessage());
}

$messages = [
    'contact' => $m['thanks'],
    'verify' => $m['received'],
    'gallery' => $m['placement'],
];
form_ok($messages[$type]);
