import { test, expect } from '@playwright/test';

const EXAM_BASE = process.env.EXAM_LOCAL_URL || 'http://127.0.0.1:8082';
const runLiveOnly = process.env.RUN_LIVE_READONLY === '1';

test.describe('Exam Portal E2E (local, mocked API)', () => {
  test.skip(runLiveOnly, 'Skipped during live read-only run');

  test('student login page renders cleanly on desktop and mobile', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (err) => errors.push(err.message));

    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto(`${EXAM_BASE}/index.html`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#app')).toBeVisible();
    await page.waitForTimeout(400);
    const desktopOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth > window.innerWidth + 2
    );
    expect(desktopOverflow).toBe(false);

    await page.setViewportSize({ width: 390, height: 844 });
    await page.waitForTimeout(200);
    const mobileOverflow = await page.evaluate(
      () => document.documentElement.scrollWidth > window.innerWidth + 2
    );
    expect(mobileOverflow).toBe(false);
    expect(errors).toEqual([]);
  });

  test('admin login shows error alert on invalid credentials', async ({ page }) => {
    await page.route('**/api/v1/auth/login', (route) =>
      route.fulfill({
        status: 401,
        contentType: 'application/json',
        body: JSON.stringify({ message: 'Invalid username or password.' }),
      })
    );

    await page.goto(`${EXAM_BASE}/admin.html`, { waitUntil: 'domcontentloaded' });
    await page.fill('#username', 'qa_invalid_user');
    await page.fill('#password', 'wrong-password');
    await page.click('#login-btn');
    await expect(page.locator('#login-alert')).toBeVisible();
    await expect(page.locator('#login-alert-text')).toContainText(/invalid/i);
  });

  test('Admin Exam Access exposes 1-12 hour selector and sends chosen hours', async ({ page }) => {
    let submittedPayload = null;
    await page.route('**/api/v1/**', (route) => {
      const url = route.request().url();
      const method = route.request().method();
      if (url.includes('/auth/login')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            token: 'qa-admin-token',
            user: { id: 1, username: 'admin', name: 'Admin', role: 'admin' },
          }),
        });
      }
      if (url.includes('/centre-exam-access/centres')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            centres: [
              { code: '202600040', name: 'Matrix Computer Institute', owner: 'Sachin', open: false, expires_at: null },
            ],
          }),
        });
      }
      if (url.includes('/centre-exam-access/open-centres') && method === 'POST') {
        submittedPayload = JSON.parse(route.request().postData() || '{}');
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ message: 'Main exams are open for 1 ATC(s) for 12 hours.', count: 1 }),
        });
      }
      if (url.includes('/live/active')) {
        return route.fulfill({ status: 200, contentType: 'application/json', body: '[]' });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    });

    await page.goto(`${EXAM_BASE}/admin.html`, { waitUntil: 'domcontentloaded' });
    await page.fill('#username', 'admin');
    await page.fill('#password', 'qa-pass');
    await page.click('#login-btn');
    await page.locator('.sidebar-link[data-page="exam-access"]').click();

    const hoursSel = page.locator('#admin-access-hours');
    await expect(hoursSel).toBeVisible();
    await expect(hoursSel.locator('option')).toHaveCount(12);
    await expect(hoursSel).toHaveValue('3');

    await page.locator('.admin-access-check').first().check();
    await expect(page.locator('#admin-access-open')).toContainText('Open selected for 3 hours (1)');

    await hoursSel.selectOption('1');
    await expect(page.locator('#admin-access-open')).toContainText('Open selected for 1 hour (1)');

    await hoursSel.selectOption('12');
    await expect(page.locator('#admin-access-open')).toContainText('Open selected for 12 hours (1)');

    await page.fill('#admin-access-password', 'qa-pass');
    await page.click('#admin-access-open');

    await expect.poll(() => submittedPayload).not.toBeNull();
    expect(submittedPayload.hours).toBe(12);
    expect(submittedPayload.centres).toEqual(['202600040']);
  });

  test('ATC Exam Access exposes 1-12 hour selector and sends chosen hours', async ({ page }) => {
    let submittedPayload = null;
    await page.route('**/api/v1/**', (route) => {
      const url = route.request().url();
      const method = route.request().method();
      if (url.includes('/auth/login')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            token: 'qa-atc-token',
            user: { id: 2, username: '202600040', name: 'Sachin', role: 'atc', centre_id: '202600040' },
          }),
        });
      }
      if (url.includes('/centre-exam-access/open') && method === 'POST') {
        submittedPayload = JSON.parse(route.request().postData() || '{}');
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ open: true, message: 'Main exams are open for 6 hours.' }),
        });
      }
      if (url.endsWith('/centre-exam-access')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ open: false, expires_at: null, students: [] }),
        });
      }
      if (url.includes('/live/active')) {
        return route.fulfill({ status: 200, contentType: 'application/json', body: '[]' });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: '[]' });
    });

    await page.goto(`${EXAM_BASE}/admin.html`, { waitUntil: 'domcontentloaded' });
    await page.fill('#username', '202600040');
    await page.fill('#password', 'qa-pass');
    await page.click('#login-btn');
    await page.locator('.sidebar-link[data-page="atc-access"]').click();

    const hoursSel = page.locator('#centre-access-hours');
    await expect(hoursSel).toBeVisible();
    await expect(hoursSel.locator('option')).toHaveCount(12);
    await hoursSel.selectOption('6');
    await expect(page.locator('#centre-access-open')).toContainText('Open exams for 6 hours');

    await page.fill('#centre-access-password', 'qa-pass');
    await page.click('#centre-access-open');

    await expect.poll(() => submittedPayload).not.toBeNull();
    expect(submittedPayload.hours).toBe(6);
    expect(submittedPayload.scope).toBe('all');
  });

  test('closed centre exam shows calm Exam Not Open Yet notice instead of red error', async ({ page }) => {
    await page.addInitScript(() => {
      const user = { id: 10, name: 'QA Student', identifier: 'GIIT202699', role: 'student' };
      localStorage.setItem('gyanam_student_token', 'qa-student-token');
      localStorage.setItem('gyanam_student_user', JSON.stringify(user));
      localStorage.setItem('gyanam_student_session', JSON.stringify({
        token: 'qa-student-token',
        user,
        loginTime: Date.now(),
      }));
    });
    await page.route('**/api/v1/**', (route) => {
      const url = route.request().url();
      if (url.includes('/student/exam/50/questions')) {
        return route.fulfill({
          status: 403,
          contentType: 'application/json',
          body: JSON.stringify({
            message: 'Exams are closed at your centre. Ask your ATC to open them from the exam portal.',
          }),
        });
      }
      if (url.includes('/student/exams')) {
        return route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify([
            { id: 50, title: 'CCPP MAIN', exam_type: 'main', status: 'assigned', duration: 60, centre_open: false },
          ]),
        });
      }
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ id: 10, name: 'QA Student', identifier: 'GIIT202699', exams: [] }),
      });
    });

    await page.goto(`${EXAM_BASE}/exam?id=50`, { waitUntil: 'domcontentloaded' });
    await expect(page.getByRole('heading', { name: /Exam Not Open Yet/i })).toBeVisible();
    await expect(page.getByText(/Failed to Load Exam/i)).toHaveCount(0);
    await expect(page.getByRole('button', { name: /Check Again/i })).toBeVisible();
    await expect(page.getByRole('button', { name: /Back to Dashboard/i })).toBeVisible();
  });
});
