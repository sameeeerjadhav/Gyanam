import { test, expect } from '@playwright/test';

const PORTAL_URL = 'https://portal.gyanamindia.com';
const EXAM_URL = 'https://exam.gyanamindia.com';
const enabled = process.env.RUN_LIVE_READONLY === '1';

test.describe('Live Read-Only Smoke & Security Checks', () => {
  test.skip(!enabled, 'Set RUN_LIVE_READONLY=1 to run read-only live checks');

  test('portal login page loads cleanly on desktop and mobile', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    const res = await page.goto(PORTAL_URL, { waitUntil: 'domcontentloaded' });
    expect(res?.status()).toBe(200);
    const body = await page.locator('body').innerText();
    expect(body).not.toMatch(/(Fatal error|Parse error|SQLSTATE)/i);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForTimeout(200);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2);
    expect(overflow).toBe(false);
    expect(errors).toEqual([]);
  });

  test('portal verify_certificate handles invalid provisional and official tokens', async ({ page }) => {
    const resProv = await page.goto(`${PORTAL_URL}/verify_certificate.php?pt=invalidtoken`, { waitUntil: 'domcontentloaded' });
    expect(resProv?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Provisional certificate not found or invalid/i);

    const resOff = await page.goto(`${PORTAL_URL}/verify_certificate.php?t=invalidtoken`, { waitUntil: 'domcontentloaded' });
    expect(resOff?.status()).toBe(200);
    await expect(page.locator('body')).toContainText(/Certificate not found or invalid/i);
  });

  test('exam portal student & admin login pages load without JS errors', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    const res1 = await page.goto(EXAM_URL, { waitUntil: 'domcontentloaded' });
    expect(res1?.status()).toBe(200);
    const res2 = await page.goto(`${EXAM_URL}/admin.html`, { waitUntil: 'domcontentloaded' });
    expect(res2?.status()).toBe(200);
    await expect(page.locator('#login-form')).toBeVisible();
    expect(errors).toEqual([]);
  });

  test('sensitive files are NOT publicly exposed', async ({ request }) => {
    const checks = [
      `${PORTAL_URL}/.git/HEAD`,
      `${PORTAL_URL}/config/db.php`,
      `${EXAM_URL}/gyanam-backend/.env`,
      `${EXAM_URL}/generate_token.php`,
    ];
    for (const url of checks) {
      const res = await request.get(url);
      const status = res.status();
      const body = await res.text();
      // Portal 403/404 ErrorDocument may render /index.php with 403/404 OR 200 login page; ensure secrets are absent
      expect(body, `Potential exposure at ${url} (HTTP ${status})`).not.toMatch(/(APP_KEY=|DB_PASSWORD=|ref:\s*refs\/heads\/|\$dbPass|\$pdo\s*=|generate_token)/i);
    }
  });
});
