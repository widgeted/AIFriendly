<?php
declare(strict_types=1);

/**
 * Small filesystem/store helpers shared by the API, CLI and admin console.
 * No database, no external services. All paths live under .data/.
 */

if (!defined('AF_ROOT')) {
    define('AF_ROOT', dirname(__DIR__, 2));
}

function af_data_dir(): string
{
    $dir = AF_ROOT . '/.data';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return $dir;
}

function af_data_path(string $sub, int $mode = 0750): string
{
    $dir = af_data_dir() . '/' . trim($sub, '/');
    if (!is_dir($dir)) {
        @mkdir($dir, $mode, true);
    }
    if ($mode === 0700 && is_dir($dir)) {
        @chmod($dir, 0700);
    }
    return $dir;
}

/** @return mixed */
function af_read_json(string $file, mixed $fallback = [])
{
    if (!is_file($file)) {
        return $fallback;
    }
    $raw = @file_get_contents($file);
    if ($raw === false || $raw === '') {
        return $fallback;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $fallback;
}

function af_write_json(string $file, mixed $data, int $mode = 0640): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        return false;
    }
    $tmp = @tempnam($dir, '.tmp-');
    if ($tmp === false) {
        return false;
    }
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($json === false || @file_put_contents($tmp, $json . "\n") === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    @chmod($file, $mode);
    return true;
}

function af_append_jsonl(string $file, array $row): bool
{
    $dir = dirname($file);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true)) {
        return false;
    }
    $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($line === false) {
        return false;
    }
    $fp = @fopen($file, 'ab');
    if (!$fp) {
        return false;
    }
    flock($fp, LOCK_EX);
    $ok = fwrite($fp, $line . "\n") !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    if ($ok) {
        @chmod($file, 0640);
    }
    return $ok;
}

/** @return list<array<string,mixed>> */
function af_read_jsonl(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $rows = [];
    $fp = @fopen($file, 'rb');
    if (!$fp) {
        return [];
    }
    while (($line = fgets($fp)) !== false) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    fclose($fp);
    return $rows;
}
