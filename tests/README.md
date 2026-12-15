# Tests

Three layers, all dependency-free:

```bash
php tests/unit.php          # TOTP, URL/SSRF guards, spam, scrub, backup, i18n parity
bash tests/lint.sh          # PHP, shell and JS syntax
SMOKE=1 bash tests/smoke.sh # deployed routes, blocked paths, headers, API errors
bash tests/run.sh           # unit + lint; add SMOKE=1 for the deployed smoke pass
```

`tests/unit.php` uses a temporary `AF_ROOT`; it never opens the live `.data`
directory.

## Not yet committed

Browser-level checks are still external because they need Playwright and a
running server:

- axe-core on every public page (WCAG A/AA);
- html-validate on the rendered HTML;
- 320/390/768/1024/1440 px overflow and screenshot review;
- scanner result interaction, form submission, admin login/2FA/status/blocklist.

Those should become a Playwright test project before the next large layout
change. A future CI job can run `tests/unit.php` and `tests/lint.sh` on every
push; the deployed smoke pass belongs in a scheduled job with `BASE_URL`.
