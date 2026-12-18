import { defineConfig, devices } from '@playwright/test';

export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  workers: 1,
  // Add action timeout and expect timeout for more stability
  timeout: 60000,
  expect: {
    timeout: 10000,
  },
  reporter: [
    ['html', { open: 'never' }],
    ['junit', { outputFile: 'tests/e2e-results.xml' }],
  ],
  use: {
    baseURL: process.env.BASE_URL || 'http://127.0.0.1:8000',
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
  },
  projects: [
    {
      name: 'auth',
      testMatch: /auth\.spec\.js/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'chromium',
      // e2e/rehearsal/ runs against a live staging install, through
      // playwright.rehearsal.config.js, never against this fake-mode server.
      // Matched against absolute paths, so anchored on e2e/ rather than any
      // folder that happens to end in "rehearsal".
      testIgnore: [/auth\.spec\.js/, /[\\/]e2e[\\/]rehearsal[\\/]/],
      dependencies: ['auth'],
      use: { ...devices['Desktop Chrome'] },
    },
  ],
  webServer: {
    // TWILIO_FAKE_MODE records Twilio API calls (voicemail recording deletes,
    // /media fetches) in the database instead of sending them, and serves
    // /fake-twilio/requests so specs can assert on them.
    command: 'E2E_TESTING=1 ENVIRONMENT=test php artisan migrate --force && E2E_TESTING=1 ENVIRONMENT=test php artisan db:seed --class=TestEnvironmentSeeder --force && E2E_TESTING=1 ENVIRONMENT=test TWILIO_FAKE_MODE=true php -S 127.0.0.1:8000 -t . server.php 2>/dev/null',
    url: 'http://127.0.0.1:8000',
    reuseExistingServer: false,
    timeout: 120 * 1000,
  },
});
