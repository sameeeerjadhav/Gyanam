import { test, expect } from '@playwright/test';

const PORTAL_BASE = process.env.PORTAL_LOCAL_URL || 'http://127.0.0.1:8081';
const runLiveOnly = process.env.RUN_LIVE_READONLY === '1';

const PUBLIC_PAGES = [
  'about-us.php',
  'contact-us.php',
  'pricing.php',
  'privacy-policy.php',
  'refund-policy.php',
  'terms-and-conditions.php',
];

test.describe('Portal Public Pages (local PHP server)', () => {
  test.skip(runLiveOnly, 'Skipped during live read-only run');

  for (const path of PUBLIC_PAGES) {
    test(`${path} returns 200 with no PHP errors or JS errors`, async ({ page }) => {
      const jsErrors = [];
      page.on('pageerror', (err) => jsErrors.push(err.message));

      const res = await page.goto(`${PORTAL_BASE}/${path}`, { waitUntil: 'domcontentloaded' });
      expect(res?.status()).toBe(200);
      const bodyText = await page.locator('body').innerText();
      expect(bodyText.length).toBeGreaterThan(20);
      expect(bodyText).not.toMatch(/(Fatal error|Parse error|Uncaught Error|Warning: require|Notice: Undefined)/i);
      expect(jsErrors).toEqual([]);
    });
  }
});
