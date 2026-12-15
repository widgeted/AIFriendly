# AI Friendly — operations

This is the private operator layer for forms, moderation, backups and aggregate
metrics. It is deliberately small: PHP, JSONL/SQLite-free storage, no framework,
no third-party analytics.

All commands run as the web user:

```bash
cd /www/aifriendly
sudo -u www php bin/admin ...
sudo -u www php bin/inbox ...
sudo -u www php bin/metrics ...
```

`/bin/`, `/tools/`, `/app/` and `/.data/` are blocked by nginx.

## 1. Private console

The console lives at a random path stored in `.data/admin/config.json` and is
not linked from the public site. It is disabled (404) until you initialise it.

```bash
sudo -u www php bin/admin init
```

This creates a random console path, the username `admin`, a password, a TOTP
secret and `.data/admin/totp-qr.png`. **2FA is off by default**: sign in with
username + password. The Security page shows the QR image; scan it and enter
the current 6-digit code to enable 2FA, or leave it off.

If the deployment was provisioned with `.data/admin/INITIAL-CREDENTIALS.txt`
(root `0600`), read it once, sign in with the username/password, change the
password on the Security page, then delete the file. It is not part of the site
backup.

Then optionally restrict the console to known addresses (in addition to the
login):

```bash
sudo -u www php bin/admin allow --add=203.0.113.10
sudo -u www php bin/admin allow --add=198.51.100.0/24
sudo -u www php bin/admin allow --list
sudo -u www php bin/admin allow --remove=203.0.113.10
```

For a second network layer, put Cloudflare Access in front of the random path,
or add an nginx `allow`/`deny` block. The application allowlist is deliberately
small; it is not a substitute for Cloudflare Access.

Console pages: Inbox, Verification queue, Gallery queue, Scan health, Blocklist,
Security, plus a record detail view. Login uses username + password hash,
optional TOTP, CSRF tokens, IP-based login rate limiting, an 8-hour idle
session and an audit log (`.data/admin/audit.jsonl`). The Security page also changes the
password and enables/disables 2FA.

Security properties:

- session cookie is `Secure`, `HttpOnly`, `SameSite=Strict`, scoped to the
  random console path;
- no inline scripts or styles (the site CSP still applies);
- logout is POST + CSRF;
- destructive purge requires an explicit confirmation checkbox;
- the public site never sets a cookie.

If you forget the password, or need to recover from a lost authenticator:

```bash
sudo -u www php bin/admin passwd
sudo -u www php bin/admin twofa off
sudo -u www php bin/admin totp --secret
sudo -u www php bin/admin qr
```

`twofa off` and `qr` require shell access as the web user; they are not exposed
to the browser.

## 2. Notifications

Configure one or both channels:

```bash
sudo -u www php bin/admin notify --email=ops@example.com
sudo -u www php bin/admin notify --webhook=https://example.com/aifriendly-hook
sudo -u www php bin/admin notify --clear
sudo -u www php bin/admin test-notify
```

Webhook payloads are JSON (`form.submitted`) signed with
`X-AI-Friendly-Signature: sha256=<hmac>` using the secret in the admin config.
Only HTTPS is accepted, with a loopback HTTP exception for a local test receiver.
Email uses PHP `mail()`; it needs a working MTA. If neither channel is
configured, submissions are still stored and a local line is written to
`.data/admin/notifications.log` (no message body).

Notifications never block a form response: failures are logged and the
submission remains in the inbox.

## 3. Inbox CLI

```bash
bin/inbox list [--type=contact|verify|gallery] [--status=new] [--spam] [--limit=50]
bin/inbox show <full-id>
bin/inbox status <full-id> reviewing --note="..."   # new|reviewing|accepted|rejected|spam|archived|deleted
bin/inbox export --format=json|csv [--status=...] [--output=/path/file]
bin/inbox delete <full-id>                            # mark deleted
bin/inbox delete <full-id> --purge --yes              # permanent removal
bin/inbox reindex --yes                               # add ids/spam metadata to legacy records
bin/inbox stats
```

Spam is **marked, never discarded**. Scores use keywords (including
multilingual price/SEO terms), link count, language mismatch, disposable
domains, blocklist matches and repeated email/name/IP/message patterns. The
record keeps `spam_score` and `spam_reasons`; high scores move to the Spam view
and out of the normal queues. Review and correct false positives in the console.

## 4. Encrypted backups

```bash
bin/inbox backup --retain=30
bin/inbox backup --retain=30 --dest=/mnt/offsite/aifriendly-inbox
bin/inbox restore /path/inbox-YYYYmmdd-HHmmss.enc --output=/path/restore.json
```

- Backups contain inbox records plus moderation status, gzipped and encrypted
  with AES-256-GCM.
- Key: `.data/admin/backup.key` (0600). **Back the key up separately, offline.**
  Without it the backups cannot be restored.
- Default destination: `.data/backups/` (0700). Files are 0600.
- Retention: encrypted files older than the `--retain` window are removed.
  The daily cron uses 30 days.
- `restore` writes a JSON bundle; it does not overwrite live data automatically.
- A deleted record can remain inside encrypted backups until the retention
  window expires. Say this when answering deletion requests.

## 5. Aggregate metrics

```bash
bin/metrics aggregate [--days=2] [--date=YYYY-MM-DD]
bin/metrics summary [--days=14]
bin/metrics prune
```

Daily metrics are in `.data/metrics/daily/YYYY-MM-DD.json`:

- scan count, success/error, cache hits, p95/avg latency;
- form counts by type and spam count;
- top 20 404 paths.

Raw scan events store only timestamp, duration, success and cache-hit flags.
404 events store a sanitized path with the query string removed. No IP
addresses, user agents, cookies, referrer data or scanned URLs are stored.
There is no visitor tracking.

Cron source is `tools/aifriendly-ops.cron` (installed at `/etc/cron.d/aifriendly-ops`):

- 00:10 — aggregate the previous day, prune raw data;
- 00:30 — refresh `sitemap.xml` lastmod from app/page/lang mtimes;
- 03:20 — encrypted inbox backup with 30-day rotation;
- 03:40 — scrub IP hashes and user agents older than 30 days.

Install or refresh it with:

```bash
sudo cp tools/aifriendly-ops.cron /etc/cron.d/aifriendly-ops
sudo chmod 0644 /etc/cron.d/aifriendly-ops
```

## 6. Runtime socket and healthcheck

PHP-FPM 8.2 must listen on `/run/php/php-cgi-82.sock`, **never under `/tmp`**.
On 2026-12-10 `/tmp/php-cgi-82.sock` was removed by the temporary-directory
cleaner while the FPM master kept running; nginx returned 502 until FPM was
restarted. The socket is now in `/run/php` and recreated on boot by:

```text
/etc/tmpfiles.d/aifriendly-php.conf
d /run/php 0755 www www -
```

All active nginx configs point at the `/run` path:

- `aifriendly.fyi.conf`
- `enable-php-82.conf`
- `phpfpm_status.conf`

`php-fpm-82` also has a systemd drop-in with `Restart=always` and an
`After=systemd-tmpfiles-setup.service` dependency.

A root cron job checks the site every minute:

```text
/etc/cron.d/aifriendly-health
* * * * * root /usr/local/sbin/aifriendly-healthcheck
```

The source is `tools/aifriendly-healthcheck` and `tools/aifriendly-health.cron`.
It retries after `502/503/504/000`, restarts PHP-FPM, then nginx if still down,
logs to `/var/log/aifriendly-health.log` (rotated at 1 MB), and uses `flock` so
overlapping runs cannot fight. Tested by deleting the socket: local 502 →
healthcheck → 200.

For real outage alerting, point an external uptime monitor (UptimeRobot,
Better Stack, etc.) at `https://aifriendly.fyi/`. The local check can restart
services; an external monitor tells you when the whole server is unreachable.

## 7. Data retention and deletion

- Inbox: kept while a conversation/review is active, up to 24 months.
- IP hash + user agent: removed from live records after **30 days** by
  `bin/inbox scrub --days=30 --yes` in the daily cron. The IP value is a keyed
  HMAC (`.data/admin/ip.key`, 0600), not a reversible IP hash. The key is not
  needed to restore inbox content, but losing it resets repeat-IP matching.
- Status/notes: same as the record.
- Encrypted backups: 30 days by default (a deleted record may remain in an
  older encrypted backup until that window expires).
- Raw scan/404 events: 30 days; daily summaries: 365 days.
- Audit log: operator actions only; rotate manually if it grows.
- Delete a submission with `bin/inbox delete <id> --purge --yes`; the console
  has the same action behind a confirmation checkbox.

Do not put the backup key, admin config or `.data/` into git, the website backup
archive, or a public bucket.
