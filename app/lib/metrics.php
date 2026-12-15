<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/inbox.php';

/**
 * Privacy-preserving operational metrics.
 * No visitor identifiers, IP addresses, user agents, cookies or scan URLs.
 */

function metrics_dir(): string
{
    return af_data_path('metrics');
}

function metrics_scan_log(float $start, bool $ok, bool $cache): void
{
    $ms = max(0, (int) round((microtime(true) - $start) * 1000));
    af_append_jsonl(metrics_dir() . '/scan-' . gmdate('Y-m-d') . '.jsonl', [
        't' => time(),
        'ms' => $ms,
        'ok' => $ok,
        'cache' => $cache,
    ]);
}

function metrics_normalize_path(string $path): string
{
    $path = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $path) ?? '');
    $path = preg_replace('~/{2,}~', '/', $path) ?? $path;
    // Keep useful route shapes, redact tokens / emails / long IDs.
    $path = preg_replace('~/[0-9a-f]{16,}(?=/|$)~i', '/*', $path) ?? $path;
    $path = preg_replace('~/[^/]*@[^/]*~', '/*', $path) ?? $path;
    $path = preg_replace('~/\d{5,}(?=/|$)~', '/*', $path) ?? $path;
    $path = preg_replace('~/[A-Za-z0-9_-]{32,}(?=/|$)~', '/*', $path) ?? $path;
    return substr($path, 0, 240);
}

function metrics_404_log(string $path): void
{
    $path = metrics_normalize_path($path);
    if ($path === '') {
        return;
    }
    af_append_jsonl(metrics_dir() . '/404-' . gmdate('Y-m-d') . '.jsonl', [
        't' => time(),
        'path' => $path,
    ]);
}

/** @return Array{d: string, scans: int, ok: int, errors: int, cache: int, p95_ms: int, avg_ms: int, forms: array<string,int>, spam: int, top_404: array<int,array{path:string,count:int}>} */
function metrics_aggregate_day(string $date): array
{
    $scanFile = metrics_dir() . '/scan-' . $date . '.jsonl';
    $events = af_read_jsonl($scanFile);
    $count = count($events);
    $ok = 0;
    $cache = 0;
    $durations = [];
    foreach ($events as $event) {
        if (!empty($event['ok'])) {
            $ok++;
        }
        if (!empty($event['cache'])) {
            $cache++;
        }
        if (isset($event['ms']) && is_numeric($event['ms'])) {
            $durations[] = max(0, (int) $event['ms']);
        }
    }
    sort($durations, SORT_NUMERIC);
    $p95 = 0;
    if ($durations) {
        $idx = (int) floor(0.95 * (count($durations) - 1));
        $p95 = $durations[$idx];
    }
    $avg = $durations ? (int) round(array_sum($durations) / count($durations)) : 0;

    $paths = [];
    foreach (af_read_jsonl(metrics_dir() . '/404-' . $date . '.jsonl') as $row) {
        $path = (string) ($row['path'] ?? '');
        if ($path !== '') {
            $paths[$path] = ($paths[$path] ?? 0) + 1;
        }
    }
    arsort($paths, SORT_NUMERIC);
    $top = [];
    foreach (array_slice($paths, 0, 20, true) as $path => $n) {
        $top[] = ['path' => $path, 'count' => $n];
    }

    $forms = [];
    $spam = 0;
    foreach (inbox_read_all() as $row) {
        if (substr((string) ($row['created_at'] ?? ''), 0, 10) !== $date) {
            continue;
        }
        $type = (string) ($row['type'] ?? 'contact');
        $forms[$type] = ($forms[$type] ?? 0) + 1;
        if (!empty($row['spam'])) {
            $spam++;
        }
    }

    $summary = [
        'd' => $date,
        'scans' => $count,
        'ok' => $ok,
        'errors' => $count - $ok,
        'cache' => $cache,
        'p95_ms' => $p95,
        'avg_ms' => $avg,
        'forms' => $forms,
        'spam' => $spam,
        'top_404' => $top,
    ];
    af_write_json(metrics_dir() . '/daily/' . $date . '.json', $summary);
    return $summary;
}

/** @return list<array<string,mixed>> */
function metrics_daily(int $days = 14): array
{
    $out = [];
    for ($i = 0; $i < max(1, $days); $i++) {
        $date = gmdate('Y-m-d', time() - $i * 86400);
        $row = af_read_json(metrics_dir() . '/daily/' . $date . '.json', []);
        if (is_array($row) && $row !== []) {
            $out[] = $row;
        }
    }
    return $out;
}

function metrics_prune(int $rawDays = 30, int $dailyDays = 365): void
{
    $cutRaw = time() - max(1, $rawDays) * 86400;
    $cutDaily = time() - max(1, $dailyDays) * 86400;
    foreach (glob(metrics_dir() . '/scan-*.jsonl') ?: [] as $file) {
        if (@filemtime($file) < $cutRaw) {
            @unlink($file);
        }
    }
    foreach (glob(metrics_dir() . '/404-*.jsonl') ?: [] as $file) {
        if (@filemtime($file) < $cutRaw) {
            @unlink($file);
        }
    }
    foreach (glob(metrics_dir() . '/daily/*.json') ?: [] as $file) {
        if (@filemtime($file) < $cutDaily) {
            @unlink($file);
        }
    }
}
