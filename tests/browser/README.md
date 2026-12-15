# Browser checks

Requires Node and a Chromium binary.

```bash
cd tests/browser
npm install
CHROME_PATH=/path/to/chrome BASE_URL=https://aifriendly.fyi node public.cjs
```

The script checks public pages at 1440/390 for status and horizontal overflow,
runs axe WCAG A/AA on every page at 1440, and runs the English/Chinese scanner
against aifriendly.fyi (18 rows, standard link, Chinese detail/fix).

For a local server without network egress, start one and set `BASE_URL`; add
`--host-resolver-rules` in the launch args only if the test runs against a
mapped hostname.
