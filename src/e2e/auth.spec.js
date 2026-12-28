import { test, expect, resetDatabase } from './fixtures/auth.js';

test.describe('Authentication', () => {
  test.beforeAll(() => {
    // Reset database first
    resetDatabase();
  });

  test('login with Yap admin credentials', async ({ page, baseURL }) => {
    await page.goto(`${baseURL}/admin/login`);
    await page.waitForLoadState('networkidle');

    // Toolpad SignInPage uses MUI TextField - find by label or placeholder
    const usernameField = page.getByLabel(/username/i).or(page.getByPlaceholder(/username/i)).or(page.locator('input[type="text"]').first());
    const passwordField = page.getByLabel(/password/i).or(page.locator('input[type="password"]'));

    await usernameField.fill('admin');
    await passwordField.fill('admin');
    await page.getByRole('button', { name: /sign in/i }).click();

    await page.waitForURL('**/dashboard');
    await expect(page.locator('text=Welcome')).toBeVisible();
  });

  test('shows version on login page', async ({ page, baseURL }) => {
    await page.goto(`${baseURL}/admin/login`);
    await page.waitForLoadState('networkidle');

    await expect(page.locator('text=Version')).toBeVisible();
  });

  test('shows error for invalid credentials', async ({ page, baseURL }) => {
    await page.goto(`${baseURL}/admin/login`);
    await page.waitForLoadState('networkidle');

    const usernameField = page.getByLabel(/username/i).or(page.getByPlaceholder(/username/i)).or(page.locator('input[type="text"]').first());
    const passwordField = page.getByLabel(/password/i).or(page.locator('input[type="password"]'));

    await usernameField.fill('wronguser');
    await passwordField.fill('wrongpass');
    await page.getByRole('button', { name: /sign in/i }).click();

    // Should stay on login page or show error
    await expect(page).toHaveURL(/.*login/);
  });

  // #1780: the login worked, but the server doesn't accept the new token, for
  // example because the web server drops the Authorization header.
  async function signIn(page, baseURL) {
    await page.goto(`${baseURL}/admin/login`);
    await page.waitForLoadState('networkidle');
    await page.locator('input[type="text"]').first().fill('admin');
    await page.locator('input[type="password"]').fill('admin');
    const login = page.waitForResponse((r) => r.url().endsWith('/api/v1/login'));
    await page.getByRole('button', { name: /sign in/i }).click();
    expect((await login).status()).toBe(200);
  }

  const storedSession = (page) => page.evaluate(() => localStorage.getItem('session'));

  const rejectUser = (page, status) => page.route('**/api/v1/user', (route) => route.fulfill({
    status,
    json: { message: 'Unauthenticated.' },
  }));

  test('explains when the Authorization header does not reach the server', async ({ page, baseURL }) => {
    await page.route('**/api/v1/user', async (route) => {
      const headers = await route.request().allHeaders();
      delete headers.authorization;
      await route.continue({ headers });
    });
    const validation = page.waitForResponse((r) => r.url().endsWith('/api/v1/user'));
    await signIn(page, baseURL);
    expect((await validation).status()).toBe(401);

    const alert = page.getByRole('alert');
    await expect(alert).toContainText('username and password were accepted');
    await expect(alert).toContainText('Authorization header');
    await expect(alert).toContainText('.htaccess');
    await expect(page).toHaveURL(/\/admin\/login$/);
    expect(await storedSession(page)).toBeNull();

    // Once the server is fixed, the same form signs in.
    await page.unroute('**/api/v1/user');
    await page.locator('input[type="text"]').first().fill('admin');
    await page.locator('input[type="password"]').fill('admin');
    await page.getByRole('button', { name: /sign in/i }).click();
    await page.waitForURL('**/dashboard');
    await expect(page.locator('text=Welcome')).toBeVisible();
  });

  test('explains a 419 after login, in English when localizations fail to load', async ({ page, baseURL }) => {
    await page.route('**/api/v1/settings/localizations*', (route) => route.fulfill({ status: 500, json: {} }));
    await rejectUser(page, 419);
    await signIn(page, baseURL);

    await expect(page.getByRole('alert')).toContainText('username and password were accepted');
    await expect(page).toHaveURL(/\/admin\/login$/);
    expect(await storedSession(page)).toBeNull();
  });

  test('explains the rejected session in the chosen language', async ({ page, baseURL }) => {
    await page.addInitScript(() => localStorage.setItem('preferredLanguage', 'es-US'));
    await rejectUser(page, 401);
    await signIn(page, baseURL);

    await expect(page.getByRole('alert')).toContainText('contraseña fueron aceptados');
  });

  test('a server error while checking the new session does not block the login', async ({ page, baseURL }) => {
    await rejectUser(page, 500);
    await signIn(page, baseURL);

    await page.waitForURL('**/dashboard');
    expect(await storedSession(page)).not.toBeNull();
  });

  test('a session that expired later returns to login without the new-session error', async ({ page, baseURL }) => {
    await signIn(page, baseURL);
    await page.waitForURL('**/dashboard');
    await rejectUser(page, 401);
    await page.reload();

    await page.waitForURL('**/login');
    await expect(page.getByRole('button', { name: /sign in/i })).toBeVisible();
    await expect(page.getByRole('alert')).toHaveCount(0);
  });
});
