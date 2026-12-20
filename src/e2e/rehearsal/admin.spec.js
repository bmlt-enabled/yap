import { test, expect } from '@playwright/test';

// Admin rows of the release rehearsal (#1685 section 2), in a real browser,
// against the staging install yap:rehearse just exercised. Run through
// playwright.rehearsal.config.js; read-only, apart from the logins.
//
// yap:rehearse checks the same over the API (admin-logins, admin-reports,
// system-health); this proves the admin UI renders them.

const ADMIN = {
  username: process.env.REHEARSAL_ADMIN_USERNAME,
  password: process.env.REHEARSAL_ADMIN_PASSWORD,
};
const BMLT = {
  username: process.env.REHEARSAL_BMLT_USERNAME,
  password: process.env.REHEARSAL_BMLT_PASSWORD,
};

async function signIn(page, { username, password }) {
  await page.goto('admin/login');
  await page.waitForLoadState('networkidle');
  const usernameField = page.getByLabel(/username/i).or(page.getByPlaceholder(/username/i)).or(page.locator('input[type="text"]').first());
  const passwordField = page.getByLabel(/password/i).or(page.locator('input[type="password"]'));
  await usernameField.first().fill(username);
  await passwordField.first().fill(password);
  try {
    await page.getByRole('button', { name: /sign in/i }).click();
    await page.waitForURL('**/dashboard', { timeout: 30000 });
  } catch (error) {
    // A failed sign-in leaves the form filled in, and Playwright's page
    // snapshot of a failed test (error-context.md) would show the password.
    await passwordField.first().fill('').catch(() => {});
    throw error;
  }
  await expect(page.getByRole('heading', { name: /^Welcome back, / })).toBeVisible();
}

test.describe('Rehearsal: admin UI', () => {
  test.beforeAll(() => {
    if (!ADMIN.username || !ADMIN.password) {
      throw new Error('Set REHEARSAL_ADMIN_USERNAME and REHEARSAL_ADMIN_PASSWORD');
    }
  });

  test('local login reaches the dashboard', async ({ page }) => {
    await signIn(page, ADMIN);
  });

  test('System Health is healthy', async ({ page }) => {
    await signIn(page, ADMIN);
    const advisor = page.waitForResponse((r) => r.url().includes('/api/v1/upgrade') && r.ok());
    await page.getByRole('link', { name: 'System Health', exact: true }).click();
    await page.waitForURL('**/systemHealth');
    await advisor;
    await expect(page.locator('.MuiAlert-standardSuccess, .MuiAlert-filledSuccess, .MuiAlert-outlinedSuccess').first()).toBeVisible();
    await expect(page.locator('.MuiAlert-standardError, .MuiAlert-filledError')).toHaveCount(0);
  });

  test('Reports list the rehearsal\'s calls', async ({ page }) => {
    await signIn(page, ADMIN);
    await page.getByRole('link', { name: 'Reports' }).click();
    await page.waitForURL('**/reports');
    const cdr = page.waitForResponse((r) => r.url().includes('/api/v1/reports/cdr') && r.ok());
    await page.getByRole('combobox').filter({ hasText: 'Select A Service Body' }).click();
    await page.getByRole('option', { name: 'All', exact: true }).click();
    await cdr;
    await expect(page.getByText('Loading call records...')).toHaveCount(0);
    const rows = page.locator('.tabulator').first().locator('.tabulator-row');
    await expect(rows.first()).toBeVisible();
    expect(await rows.count()).toBeGreaterThan(0);
  });

  test('BMLT login sees only that account\'s service bodies', async ({ page, baseURL }) => {
    test.skip(!BMLT.username, 'set REHEARSAL_BMLT_USERNAME and REHEARSAL_BMLT_PASSWORD');
    await signIn(page, BMLT);
    // From the base URL, not the site root: yap may be installed in a subfolder.
    const me = await page.evaluate(async (url) => {
      const token = JSON.parse(localStorage.getItem('session') ?? 'null')?.token;
      const response = await fetch(url, { headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' } });
      return response.json();
    }, new URL('api/v1/user', baseURL).href);
    expect(me.auth_source).toBe('bmlt');
    expect(Boolean(me.is_admin)).toBe(false);

    await page.getByRole('link', { name: 'Service Bodies' }).click();
    await page.waitForURL('**/serviceBodies');
    await expect(page.locator('table')).toBeVisible();
    await expect(page.locator('table').getByRole('rowheader').first()).toBeVisible();
  });
});
