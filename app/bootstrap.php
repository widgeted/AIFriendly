<?php
declare(strict_types=1);

/**
 * AI Friendly — request bootstrap and routing.
 * Light, server-rendered, bilingual (EN / 简体中文).
 */

const SITE_URL = 'https://aifriendly.fyi';
const APP_ROOT = __DIR__;
const SITE_ROOT = __DIR__ . '/..';
const LANGS = [
    'en' => ['html' => 'en', 'label' => 'EN', 'name' => 'English', 'og' => 'en_US'],
    'zh' => ['html' => 'zh-Hans', 'label' => '中文', 'name' => '简体中文', 'og' => 'zh_CN'],
];

const ROUTES = [
    'home' => '/',
    'standard' => '/standard/',
    'badges' => '/badges/',
    'scan' => '/scan/',
    'resources' => '/resources/',
    'about' => '/about/',
    'verify' => '/verify/',
    'gallery' => '/gallery/',
    'license' => '/license/',
    'privacy' => '/privacy/',
    'terms' => '/terms/',
];

ini_set('display_errors', '0');
ini_set('log_errors', '1');

$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$originalPath = rawurldecode((string) parse_url($requestUri, PHP_URL_PATH));
$hadTrailingSlash = $originalPath === '/' || str_ends_with($originalPath, '/');
$pathOnly = '/' . trim((string) preg_replace('#/+#', '/', $originalPath), '/');
if ($pathOnly === '//' || $pathOnly === '') {
    $pathOnly = '/';
}
if ($pathOnly !== '/') {
    $pathOnly .= '/';
}
$query = (string) ($_SERVER['QUERY_STRING'] ?? '');

// The private operator console lives at a random path stored outside the
// webroot. It is never linked from the public site; its own login + TOTP is
// the second gate. If no config exists the path simply 404s.
require_once APP_ROOT . '/lib/admin_auth.php';
$adminConfig = admin_config_load();
if ($adminConfig && $pathOnly === $adminConfig['admin_path']) {
    // Canonical trailing slash: the admin session cookie is scoped to this
    // path. Rendering the login form at /ops-xxx (without the slash) makes the
    // browser omit the cookie on POST, which used to look like an expired form.
    if ($originalPath !== $adminConfig['admin_path']) {
        header('Location: ' . $adminConfig['admin_path'] . ($query !== '' ? '?' . $query : ''), true, 301);
        exit;
    }
    require APP_ROOT . '/admin.php';
    exit;
}

if ($originalPath === '/index.php') {
    header('Location: /' . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

// Prefixless English is canonical. /en/... redirects to the unprefixed path.
if ($pathOnly === '/en/' || str_starts_with($pathOnly, '/en/')) {
    $target = substr($pathOnly, 3) ?: '/';
    header('Location: ' . $target . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}
if ($pathOnly === '/zh') {
    header('Location: /zh/' . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

$lang = 'en';
$path = $pathOnly;
if ($pathOnly === '/zh/' || str_starts_with($pathOnly, '/zh/')) {
    $lang = 'zh';
    $path = substr($pathOnly, 3) ?: '/';
}

$slug = $path === '/' ? 'home' : trim($path, '/');
if (!array_key_exists($slug, ROUTES)) {
    http_response_code(404);
    require_once APP_ROOT . '/lib/metrics.php';
    metrics_404_log($pathOnly);
    $slug = '404';
}
$page = $slug;
$pagePath = $slug === '404' ? null : ROUTES[$slug];

// Add a trailing slash to page-like URLs, preserving the query string.
if (!$hadTrailingSlash && $page !== '404' && $originalPath !== '/') {
    header('Location: ' . $pathOnly . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

$cssFile = SITE_ROOT . '/assets/css/site.css';
$jsFile = SITE_ROOT . '/assets/js/site.js';
$bootFile = SITE_ROOT . '/assets/js/boot.js';
$assetSeed = (is_file($cssFile) ? filemtime($cssFile) : 1) . ':' . (is_file($jsFile) ? filemtime($jsFile) : 1) . ':' . (is_file($bootFile) ? filemtime($bootFile) : 1);
define('ASSET_VERSION', substr(hash('sha256', $assetSeed), 0, 8));

$mediaFiles = array_merge(
    glob(SITE_ROOT . '/assets/badges/*') ?: [],
    glob(SITE_ROOT . '/assets/brand/*') ?: [],
    glob(SITE_ROOT . '/assets/kit/*') ?: [],
    [
        SITE_ROOT . '/og-en.png',
        SITE_ROOT . '/og-zh.png',
        SITE_ROOT . '/favicon.svg',
        SITE_ROOT . '/favicon-32.png',
        SITE_ROOT . '/apple-touch-icon.png',
        SITE_ROOT . '/icon-192.png',
        SITE_ROOT . '/icon-512.png',
    ]
);
sort($mediaFiles);
$mediaSeed = '';
foreach ($mediaFiles as $mediaFile) {
    $mediaSeed .= (is_file($mediaFile) ? filemtime($mediaFile) . ':' . filesize($mediaFile) : '1') . ':';
}
define('MEDIA_VERSION', substr(hash('sha256', $mediaSeed), 0, 8));

require APP_ROOT . '/i18n.php';
require APP_ROOT . '/ui.php';
ob_start('version_assets');

$T = load_lang($lang);
$langMeta = LANGS[$lang];
$meta = $T['meta'][$page] ?? $T['meta']['404'];
$canonicalPath = $pagePath ?? '/' . ltrim($path, '/');
$canonical = SITE_URL . ($lang === 'zh' ? '/zh' . ($canonicalPath === '/' ? '/' : $canonicalPath) : $canonicalPath);
$altLang = $lang === 'en' ? 'zh' : 'en';
$altPath = $pagePath ?? '/';
$altUrl = SITE_URL . ($altLang === 'zh' ? '/zh' . ($altPath === '/' ? '/' : $altPath) : $altPath);
$ogImage = SITE_URL . '/og-' . $lang . '.png';
$bodyClass = 'page-' . $page . ' lang-' . $lang;
