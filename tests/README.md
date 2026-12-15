# Tests

Three layers, all dependency-free:

```bash
php tests/unit.php          # TOTP, URL/SSRF guards, spam, scrub, backup, i18n parity
bash tests/lint.sh          # PHP, shell and JS syntax
SMOKE=1 bash tests/smoke.sh # deployed routes, blocked paths, headers, API errors
bash tests/run.sh           # unit + lint; add SMOKE=1 for smoke, BROWSER=1 for browser
```

`tests/browser/public.cjs` adds Playwright checks for public pages (1440/390
status and overflow), axe WCAG A/AA on every public page, and English/Chinese
scanner results. Install its two dev dependencies from `tests/browser/` and set
`CHROME_PATH`; it is not required for the default `run.sh` path.

`tests/unit.php` uses a temporary `AF_ROOT`; it never opens the live `.data`
directory.

## Still manual

The committed browser script covers public pages at 1440/390, axe on every
public page, and the English/Chinese scanner. Still manual before a release:

- html-validate on rendered HTML (the upstream validator has three known
  rendered-DOM false positives on every page);
- 320/768/1024 px screenshot review;
- form submission with test data and cleanup;
- admin login, 2FA, status, blocklist, purge.

The deployed smoke pass belongs in a scheduled job with `BASE_URL`; the CI
workflow runs unit and syntax checks on push.
