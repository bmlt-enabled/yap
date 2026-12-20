import { defineConfig, devices } from '@playwright/test';

// The admin UI half of the release rehearsal (#1685): e2e/rehearsal/ against
// an install someone else started, such as the yap:rehearse staging
// environment, whose admin-ui row runs it (php artisan yap:rehearse, started
// by docker/rehearsal/rehearse.sh). Unlike playwright.config.js it
// starts no server, seeds nothing and never resets a database.
//
//   BASE_URL=http://127.0.0.1:8080 \
//   REHEARSAL_ADMIN_USERNAME=... REHEARSAL_ADMIN_PASSWORD=... \
//   [REHEARSAL_BMLT_USERNAME=... REHEARSAL_BMLT_PASSWORD=...] \
//   npx playwright test -c playwright.rehearsal.config.js
if (!process.env.BASE_URL) {
  throw new Error('playwright.rehearsal.config.js needs BASE_URL: the install to check');
}

// Under docker/rehearsal/rehearse-in-docker.sh the host's loopback, where
// staging is published, is called host.docker.internal. The browser still gets
// the address it has without Docker, routed there: http://127.0.0.1 is a secure
// context (crypto.randomUUID, crypto.subtle, media devices) and http on any
// other name is not, so the admin UI would run in a different browser.
const DOCKER_HOST_NAME = 'host.docker.internal';
const base = new URL(process.env.BASE_URL);
// A trailing slash, so the spec's relative paths (page.goto('admin/login'))
// stay under an install in a subfolder (http://host/yap/admin/login).
if (!base.pathname.endsWith('/')) {
  base.pathname += '/';
}
const launchOptions = {};
if (base.hostname === DOCKER_HOST_NAME) {
  base.hostname = '127.0.0.1';
  launchOptions.args = [`--host-resolver-rules=MAP 127.0.0.1 ${DOCKER_HOST_NAME}`];
}

export default defineConfig({
  testDir: './e2e/rehearsal',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: 1,
  workers: 1,
  timeout: 90000,
  expect: {
    timeout: 20000,
  },
  reporter: [
    ['list'],
    ['junit', { outputFile: process.env.PLAYWRIGHT_JUNIT_OUTPUT_FILE || 'tests/rehearsal-admin-ui.xml' }],
  ],
  use: {
    baseURL: base.href,
    launchOptions,
    // Screenshots and traces of a live install show its call records, phone
    // numbers included. Opt in locally. yap:rehearse's admin-ui row keeps the
    // output directory (and the error-context.md page snapshots Playwright
    // writes for failed tests) in a temporary folder it deletes either way.
    trace: process.env.REHEARSAL_SCREENSHOTS ? 'retain-on-failure' : 'off',
    screenshot: process.env.REHEARSAL_SCREENSHOTS ? 'only-on-failure' : 'off',
    // A free ngrok domain shows browsers an interstitial page; this skips it.
    extraHTTPHeaders: { 'ngrok-skip-browser-warning': '1' },
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'] },
    },
  ],
});
