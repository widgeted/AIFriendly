/* Public-site browser smoke: status, overflow, axe and scanner result. */
'use strict';

const { chromium } = require('playwright-core');

const base = (process.env.BASE_URL || 'https://aifriendly.fyi').replace(/\/$/, '');
const widths = (process.env.WIDTHS || '1440,390').split(',').map(Number);
const chrome = process.env.CHROME_PATH || undefined;
const pages = ['/', '/standard/', '/badges/', '/resources/', '/scan/', '/about/', '/verify/', '/gallery/', '/privacy/', '/terms/', '/zh/'];
const axePath = require.resolve('axe-core/axe.min.js');
let failed = 0;

function check(ok, label) {
  if (ok) return;
  failed++;
  console.error('FAIL:', label);
}

(async () => {
  const browser = await chromium.launch({ executablePath: chrome, args: ['--no-sandbox'] });
  try {
    for (const width of widths) {
      const ctx = await browser.newContext({ viewport: { width, height: 900 }, bypassCSP: true });
      const page = await ctx.newPage();
      for (const path of pages) {
        const res = await page.goto(base + path, { waitUntil: 'networkidle' });
        check(res && res.status() === 200, `${width} ${path} status`);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
        check(!overflow, `${width} ${path} horizontal overflow`);
        if (width === 1440) {
          await page.addScriptTag({ path: axePath });
          const result = await page.evaluate(async () => await axe.run(document, {
            runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'] },
          }));
          check(result.violations.length === 0, `${path} axe violations: ${result.violations.map((v) => v.id).join(',')}`);
        }
      }
      await ctx.close();
    }

    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true });
    const page = await ctx.newPage();
    await page.goto(base + '/scan/?url=aifriendly.fyi', { waitUntil: 'networkidle' });
    await page.waitForSelector('.result-item', { timeout: 15000 });
    const count = await page.locator('.result-item').count();
    check(count === 18, `scanner result rows: ${count}`);
    const first = await page.locator('.result-item').first().innerText();
    check(first.includes('standard') || first.includes('标准'), 'scanner standard link');
    await page.goto(base + '/zh/scan/?url=aifriendly.fyi', { waitUntil: 'networkidle' });
    await page.waitForSelector('.result-item', { timeout: 15000 });
    const zhFirst = await page.locator('.result-item').first().innerText();
    check(zhFirst.length > 40, 'zh scanner detail/fix');
    await ctx.close();
  } finally {
    await browser.close();
  }
  if (failed) {
    console.error(`${failed} browser checks failed.`);
    process.exit(1);
  }
  console.log('OK: browser smoke, axe, overflow and scanner.');
})().catch((e) => { console.error(e); process.exit(1); });
