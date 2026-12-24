import { defineConfig } from '@playwright/test';

const runLive = process.env.RUN_LIVE_READONLY === '1';

export default defineConfig({
  testDir: './tests/e2e',
  timeout: 30000,
  retries: 0,
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    channel: 'chrome',
    headless: true,
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off',
  },
  webServer: runLive ? undefined : [
    {
      command: 'C:\\xampp\\php\\php.exe -S 127.0.0.1:8081 -t gyanamindia',
      url: 'http://127.0.0.1:8081/about-us.php',
      reuseExistingServer: true,
      timeout: 15000,
    },
    {
      command: 'C:\\xampp\\php\\php.exe -S 127.0.0.1:8082 -t gyanamexam tests/e2e/exam_router.php',
      url: 'http://127.0.0.1:8082/index.html',
      reuseExistingServer: true,
      timeout: 15000,
    },
  ],
});
