<?php
declare(strict_types=1);

require_once __DIR__ . '/store.php';

/** Inbox, moderation status, spam scoring, blocklist and encrypted backups. */

function inbox_statuses(): array
{
    return ['new', 'reviewing', 'accepted', 'rejected', 'spam', 'archived', 'deleted'];
}

/** HMAC of the client IP for abuse review; never a plain IP or reversible hash. */
function form_ip_hash(string $scope = 'form'): string
{
    $file = af_data_path('admin', 0700) . '/ip.key';
    if (!is_file($file)) {
        $key = random_bytes(32);
        @file_put_contents($file, base64_encode($key) . "\n", LOCK_EX);
        @chmod($file, 0600);
    }
    $raw = trim((string) @file_get_contents($file));
    $key = base64_decode($raw, true);
    if (!is_string($key) || strlen($key) !== 32) {
        // Do not block a legitimate form if key storage fails; the hash is
        // still scoped per request but repeat matching degrades.
        $key = hash('sha256', 'aifriendly-ip-fallback', true);
    }
    $ip = function_exists('client_ip') ? client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return hash_hmac('sha256', $scope . '|' . $ip, $key);
}

function inbox_id(array $record): string
{
    if (!empty($record['id']) && is_string($record['id'])) {
        return $record['id'];
    }
    return substr(hash('sha256', implode('|', [
        (string) ($record['created_at'] ?? ''),
        (string) ($record['type'] ?? ''),
        (string) ($record['email'] ?? ''),
        (string) ($record['message'] ?? ''),
    ])), 0, 16);
}

/** @return list<string> */
function inbox_files(): array
{
    $files = glob(af_data_path('inbox') . '/*.jsonl') ?: [];
    rsort($files, SORT_STRING);
    return $files;
}

/** @return list<array<string,mixed>> */
function inbox_read_all(): array
{
    $rows = [];
    foreach (inbox_files() as $file) {
        foreach (af_read_jsonl($file) as $row) {
            $row['id'] = inbox_id($row);
            $rows[] = $row;
        }
    }
    usort($rows, static fn(array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
    return $rows;
}

function inbox_find(string $id): ?array
{
    foreach (inbox_read_all() as $row) {
        if (hash_equals((string) $row['id'], $id)) {
            return $row;
        }
    }
    return null;
}

function inbox_append(array $record): array
{
    if (empty($record['id'])) {
        $record['id'] = bin2hex(random_bytes(8));
    }
    $file = af_data_path('inbox') . '/' . gmdate('Y-m') . '.jsonl';
    if (!af_append_jsonl($file, $record)) {
        throw new RuntimeException('The inbox is not writable.');
    }
    return $record;
}

function inbox_status_all(): array
{
    return af_read_json(af_data_path('inbox') . '/status.json', []);
}

/** @return array{status:string,note:string,updated_at:string,updated_by:string} */
function inbox_status_get(string $id): array
{
    $all = inbox_status_all();
    $row = $all[$id] ?? [];
    return [
        'status' => (string) ($row['status'] ?? 'new'),
        'note' => (string) ($row['note'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
        'updated_by' => (string) ($row['updated_by'] ?? ''),
    ];
}

function inbox_status_set(string $id, string $status, string $note = '', string $actor = 'cli'): bool
{
    if (!in_array($status, inbox_statuses(), true)) {
        throw new InvalidArgumentException('Unknown status.');
    }
    $lockFile = af_data_path('inbox') . '/status.lock';
    $fp = @fopen($lockFile, 'c+');
    if (!$fp) {
        return false;
    }
    flock($fp, LOCK_EX);
    $file = af_data_path('inbox') . '/status.json';
    $all = af_read_json($file, []);
    $all[$id] = [
        'status' => $status,
        'note' => mb_substr(trim($note), 0, 1000),
        'updated_at' => gmdate('c'),
        'updated_by' => $actor,
    ];
    $ok = af_write_json($file, $all);
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ok;
}

function inbox_delete(string $id, bool $purge = false): bool
{
    if (!$purge) {
        return inbox_status_set($id, 'deleted', 'Marked deleted from the admin console.', 'admin');
    }
    $lockFile = af_data_path('inbox') . '/purge.lock';
    $fp = @fopen($lockFile, 'c+');
    if (!$fp) {
        return false;
    }
    flock($fp, LOCK_EX);
    $found = false;
    foreach (inbox_files() as $file) {
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            continue;
        }
        flock($fh, LOCK_EX);
        rewind($fh);
        $raw = stream_get_contents($fh) ?: '';
        $kept = '';
        $changed = false;
        foreach (preg_split('/\R/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (is_array($row) && hash_equals(inbox_id($row), $id)) {
                $found = true;
                $changed = true;
                continue;
            }
            if (is_array($row)) {
                $kept .= $line . "\n";
            }
        }
        if ($changed) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $kept);
            fflush($fh);
            @chmod($file, 0640);
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    if ($found) {
        $all = inbox_status_all();
        if (isset($all[$id])) {
            unset($all[$id]);
            af_write_json(af_data_path('inbox') . '/status.json', $all);
        }
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $found;
}

/** Add stable ids and spam metadata to legacy records; idempotent. */
function inbox_reindex(): int
{
    $lockFile = af_data_path('inbox') . '/reindex.lock';
    $fp = @fopen($lockFile, 'c+');
    if (!$fp) {
        return 0;
    }
    flock($fp, LOCK_EX);
    $count = 0;
    $seen = [];
    foreach (inbox_files() as $file) {
        $rows = af_read_jsonl($file);
        $out = [];
        foreach ($rows as $row) {
            $row['id'] = inbox_id($row);
            if (isset($seen[$row['id']])) {
                $row['id'] = substr(hash('sha256', $row['id'] . '|' . $count), 0, 16);
            }
            $seen[$row['id']] = true;
            if (!isset($row['spam_score']) || !isset($row['spam_reasons'])) {
                $spam = spam_assess($row, inbox_recent(30, $row['id']));
                $row['spam_score'] = $spam['score'];
                $row['spam_reasons'] = $spam['reasons'];
                $row['spam'] = $spam['is_spam'];
            } else {
                $row['spam'] = (bool) $row['spam'];
            }
            if (!empty($row['spam']) && inbox_status_get($row['id'])['status'] === 'new') {
                inbox_status_set($row['id'], 'spam', 'Auto-marked by the spam filter.', 'filter');
            }
            $out[] = $row;
            $count++;
        }
        $tmp = @tempnam(dirname($file), '.tmp-');
        if ($tmp === false) {
            continue;
        }
        $body = '';
        foreach ($out as $row) {
            $body .= json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        if (@file_put_contents($tmp, $body) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
        } else {
            @chmod($file, 0640);
        }
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $count;
}

/** Remove IP hashes and user-agent strings from live records after 30 days. */
function inbox_scrub_pii(int $days = 30): int
{
    $cutoff = time() - max(1, $days) * 86400;
    $lockFile = af_data_path('inbox') . '/scrub.lock';
    $fp = @fopen($lockFile, 'c+');
    if (!$fp) {
        return 0;
    }
    flock($fp, LOCK_EX);
    $changed = 0;
    foreach (inbox_files() as $file) {
        $fh = @fopen($file, 'c+');
        if (!$fh) {
            continue;
        }
        flock($fh, LOCK_EX);
        rewind($fh);
        $raw = stream_get_contents($fh) ?: '';
        $out = '';
        $fileChanged = false;
        foreach (preg_split('/\R/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row)) {
                continue;
            }
            $ts = strtotime((string) ($row['created_at'] ?? ''));
            if ($ts !== false && $ts < $cutoff && (isset($row['ip_hash']) || isset($row['ua']))) {
                unset($row['ip_hash'], $row['ua']);
                $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $fileChanged = true;
                $changed++;
            }
            $out .= $line . "\n";
        }
        if ($fileChanged) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $out);
            fflush($fh);
            @chmod($file, 0640);
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    return $changed;
}

/** @return list<array<string,mixed>> */
function inbox_recent(int $days = 30, string $excludeId = ''): array
{
    $cutoff = time() - max(1, $days) * 86400;
    $rows = [];
    foreach (inbox_read_all() as $row) {
        if ($excludeId !== '' && hash_equals((string) $row['id'], $excludeId)) {
            continue;
        }
        $ts = strtotime((string) ($row['created_at'] ?? ''));
        if ($ts !== false && $ts >= $cutoff) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function inbox_domain(string $email): string
{
    $at = strrpos($email, '@');
    return $at === false ? '' : strtolower(substr($email, $at + 1));
}

/** @return array{score:int,reasons:list<string>,is_spam:bool} */
function spam_assess(array $record, ?array $recent = null): array
{
    $score = 0;
    $reasons = [];
    $add = static function (int $points, string $reason) use (&$score, &$reasons): void {
        $score += $points;
        if (!in_array($reason, $reasons, true)) {
            $reasons[] = $reason;
        }
    };

    $lang = (string) ($record['lang'] ?? 'en');
    $text = mb_strtolower(implode(' ', [
        (string) ($record['name'] ?? ''),
        (string) ($record['subject'] ?? ''),
        (string) ($record['message'] ?? ''),
        (string) ($record['evidence'] ?? ''),
        (string) ($record['url'] ?? ''),
    ]));
    $email = strtolower(trim((string) ($record['email'] ?? '')));
    $domain = inbox_domain($email);
    $ipHash = (string) ($record['ip_hash'] ?? '');
    $name = mb_strtolower(trim((string) ($record['name'] ?? '')));

    $block = blocklist_all();
    foreach ($block as $entry) {
        $type = (string) ($entry['type'] ?? '');
        $value = strtolower((string) ($entry['value'] ?? ''));
        if ($value === '') {
            continue;
        }
        if (($type === 'email' && $email === $value)
            || ($type === 'domain' && $domain === $value)
            || ($type === 'ip_hash' && $ipHash !== '' && hash_equals($value, strtolower($ipHash)))) {
            $add(6, 'blocklist:' . $type);
        }
    }

    $highRisk = [
        'seo', 'backlink', 'backlinks', 'guest post', 'casino', 'viagra', 'loan',
        'loans', 'crypto', 'bitcoin', 'forex', 'escort', 'adult traffic',
        'rank higher', 'increase traffic', 'buy followers', 'web design offer',
    ];
    $priceWords = [
        'price', 'prices', 'pricing', 'quote', 'quotation', 'cost', 'costs',
        'precio', 'prix', 'preis', 'prezzo', 'preço', 'preco', 'цена', 'цены',
        'стоимость', 'τιμή', 'harga', '価格', '見積', '가격', '견적', 'ราคา',
        'قیمت', 'मूल्य', 'दाम', 'দাম', 'ფასი', 'pretium', 'fiyat', 'ücret',
        'cena', 'ceny', 'cennik', 'tarif', 'tarifa', 'giá', '价格', '價格',
        '报价', '報價', '合作', '推广', '推廣',
    ];
    foreach ($highRisk as $word) {
        if (preg_match('/(?<![\p{L}])' . preg_quote($word, '/') . '(?![\p{L}])/u', $text)) {
            $add(3, 'keyword:' . $word);
        }
    }
    foreach ($priceWords as $word) {
        if (preg_match('/(?<![\p{L}])' . preg_quote($word, '/') . '(?![\p{L}])/u', $text)) {
            $add(2, 'keyword:' . $word);
            break;
        }
    }

    $links = preg_match_all('~https?://|www\.~i', $text);
    if ($links >= 3) {
        $add(2, 'links:' . $links);
    } elseif ($links >= 1) {
        $add(1, 'links:' . $links);
    }
    if (preg_match('~https?://(?:bit\.ly|tinyurl\.com|t\.co|goo\.gl|is\.gd|v\.gd)/~i', $text)) {
        $add(1, 'shortener');
    }

    $allLetters = preg_match_all('/\p{L}/u', $text);
    $latinLetters = preg_match_all('/\p{Latin}/u', $text);
    if ($lang === 'en' && $allLetters > 20 && ($allLetters - $latinLetters) / $allLetters > 0.25) {
        $add(1, 'language:mismatch');
    }

    $disposable = ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com', 'sharklasers.com', 'trashmail.com'];
    if ($domain !== '' && in_array($domain, $disposable, true)) {
        $add(3, 'email:disposable');
    }

    $recent ??= inbox_recent(30, (string) ($record['id'] ?? ''));
    $sameEmail = 0;
    $sameName = 0;
    $sameIp = 0;
    $sameMessage = 0;
    $msgHash = hash('sha256', mb_strtolower(trim((string) ($record['message'] ?? ''))));
    $ip = (string) ($record['ip_hash'] ?? '');
    foreach ($recent as $old) {
        if ($email !== '' && strtolower((string) ($old['email'] ?? '')) === $email) {
            $sameEmail++;
        }
        if ($name !== '' && mb_strlen($name) >= 3 && mb_strtolower((string) ($old['name'] ?? '')) === $name) {
            $sameName++;
        }
        if ($ip !== '' && hash_equals($ip, (string) ($old['ip_hash'] ?? ''))) {
            $sameIp++;
        }
        if (hash_equals($msgHash, hash('sha256', mb_strtolower(trim((string) ($old['message'] ?? '')))))) {
            $sameMessage++;
        }
    }
    if ($sameEmail >= 2) {
        $add(2, 'repeat:email');
    }
    if ($sameName >= 2) {
        $add(1, 'repeat:name');
    }
    if ($sameIp >= 3) {
        $add(1, 'repeat:ip');
    }
    if ($sameMessage >= 1) {
        $add(2, 'repeat:message');
    }

    return ['score' => $score, 'reasons' => $reasons, 'is_spam' => $score >= 4];
}

function blocklist_file(): string
{
    return af_data_path('admin', 0700) . '/blocklist.json';
}

/** @return list<array<string,mixed>> */
function blocklist_all(): array
{
    $rows = af_read_json(blocklist_file(), []);
    return is_array($rows) ? array_values($rows) : [];
}

function blocklist_add(string $type, string $value, string $note = '', string $actor = 'cli'): bool
{
    if (!in_array($type, ['email', 'domain', 'ip_hash'], true)) {
        throw new InvalidArgumentException('Unknown blocklist type.');
    }
    $value = strtolower(trim($value));
    if ($value === '') {
        throw new InvalidArgumentException('Empty blocklist value.');
    }
    $rows = blocklist_all();
    foreach ($rows as $row) {
        if (($row['type'] ?? '') === $type && strtolower((string) ($row['value'] ?? '')) === $value) {
            return true;
        }
    }
    $rows[] = [
        'id' => bin2hex(random_bytes(4)),
        'type' => $type,
        'value' => $value,
        'note' => mb_substr(trim($note), 0, 300),
        'created_at' => gmdate('c'),
        'created_by' => $actor,
    ];
    return af_write_json(blocklist_file(), $rows, 0600);
}

function blocklist_remove(string $id): bool
{
    $rows = blocklist_all();
    $kept = array_values(array_filter($rows, static fn(array $r): bool => (string) ($r['id'] ?? '') !== $id));
    if (count($kept) === count($rows)) {
        return false;
    }
    return af_write_json(blocklist_file(), $kept, 0600);
}

function inbox_stats(): array
{
    $records = inbox_read_all();
    $statuses = inbox_status_all();
    $out = ['total' => count($records), 'by_type' => [], 'by_status' => [], 'spam' => 0, 'unread' => 0];
    foreach ($records as $row) {
        $type = (string) ($row['type'] ?? 'contact');
        $out['by_type'][$type] = ($out['by_type'][$type] ?? 0) + 1;
        $status = (string) ($statuses[$row['id']]['status'] ?? 'new');
        $out['by_status'][$status] = ($out['by_status'][$status] ?? 0) + 1;
        if (!empty($row['spam'])) {
            $out['spam']++;
        }
        if ($status === 'new') {
            $out['unread']++;
        }
    }
    return $out;
}

function inbox_export_rows(array $records, string $format = 'json'): string
{
    if ($format === 'csv') {
        $fh = fopen('php://temp', 'w+');
        if ($fh === false) {
            return '';
        }
        fputcsv($fh, ['id', 'created_at', 'type', 'status', 'name', 'email', 'subject', 'url', 'level', 'message', 'evidence', 'spam_score', 'spam_reasons']);
        foreach ($records as $row) {
            $status = inbox_status_get((string) $row['id'])['status'];
            $line = $row + ['status' => $status];
            fputcsv($fh, [
                $line['id'] ?? '', $line['created_at'] ?? '', $line['type'] ?? '', $status,
                $line['name'] ?? '', $line['email'] ?? '', $line['subject'] ?? '', $line['url'] ?? '', $line['level'] ?? '',
                $line['message'] ?? '', $line['evidence'] ?? '', $line['spam_score'] ?? 0,
                implode('; ', (array) ($line['spam_reasons'] ?? [])),
            ]);
        }
        rewind($fh);
        $out = stream_get_contents($fh) ?: '';
        fclose($fh);
        return $out;
    }
    $out = [];
    foreach ($records as $row) {
        $row['status'] = inbox_status_get((string) $row['id'])['status'];
        $out[] = $row;
    }
    return json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

function inbox_backup_key(): string
{
    $dir = af_data_path('admin', 0700);
    $file = $dir . '/backup.key';
    if (!is_file($file)) {
        $key = random_bytes(32);
        if (@file_put_contents($file, base64_encode($key) . "\n", LOCK_EX) === false) {
            throw new RuntimeException('Cannot write the backup key.');
        }
        @chmod($file, 0600);
        return $key;
    }
    $raw = trim((string) @file_get_contents($file));
    $key = base64_decode($raw, true);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException('The backup key is invalid.');
    }
    return $key;
}

function inbox_backup_key_fingerprint(): string
{
    return substr(hash('sha256', inbox_backup_key()), 0, 16);
}

/** @return array{path:string,bytes:int,count:int,fingerprint:string} */
function inbox_backup(string $dest = '', int $retainDays = 30): array
{
    $dest = $dest !== '' ? $dest : af_data_path('backups', 0700);
    if (!is_dir($dest) && !@mkdir($dest, 0700, true)) {
        throw new RuntimeException('Cannot create the backup directory.');
    }
    $records = inbox_read_all();
    $bundle = json_encode([
        'version' => 1,
        'created_at' => gmdate('c'),
        'records' => $records,
        'status' => inbox_status_all(),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($bundle === false) {
        throw new RuntimeException('Cannot encode the inbox.');
    }
    $plain = gzencode($bundle, 9);
    if ($plain === false) {
        throw new RuntimeException('Cannot compress the inbox.');
    }
    $key = inbox_backup_key();
    $nonce = random_bytes(12);
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
    if ($cipher === false || !isset($tag)) {
        throw new RuntimeException('Cannot encrypt the backup.');
    }
    $path = rtrim($dest, '/') . '/inbox-' . gmdate('Ymd-His') . '.enc';
    $body = "AFBK1" . $nonce . $tag . $cipher;
    if (@file_put_contents($path, $body, LOCK_EX) === false) {
        throw new RuntimeException('Cannot write the backup.');
    }
    @chmod($path, 0600);
    foreach (glob(rtrim($dest, '/') . '/inbox-*.enc') ?: [] as $old) {
        if (@filemtime($old) < time() - max(1, $retainDays) * 86400) {
            @unlink($old);
        }
    }
    return [
        'path' => $path,
        'bytes' => strlen($body),
        'count' => count($records),
        'fingerprint' => inbox_backup_key_fingerprint(),
    ];
}

/** @return array<string,mixed> */
function inbox_restore(string $path): array
{
    $body = @file_get_contents($path);
    if ($body === false || substr($body, 0, 5) !== 'AFBK1') {
        throw new RuntimeException('Not an AI Friendly inbox backup.');
    }
    $nonce = substr($body, 5, 12);
    $tag = substr($body, 17, 16);
    $cipher = substr($body, 33);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', inbox_backup_key(), OPENSSL_RAW_DATA, $nonce, $tag);
    if ($plain === false) {
        throw new RuntimeException('Cannot decrypt the backup. Is the backup key available?');
    }
    $json = gzdecode($plain);
    if ($json === false) {
        throw new RuntimeException('Cannot decompress the backup.');
    }
    $data = json_decode($json, true);
    if (!is_array($data) || !isset($data['records'])) {
        throw new RuntimeException('The backup payload is invalid.');
    }
    return $data;
}
