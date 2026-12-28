import { test, expect, resetDatabase, sessionToken } from './fixtures/auth.js';
import { BROOKLYN, MANHATTAN } from './fixtures/seed.js';

const CALL_HANDLING = '/api/v1/callHandling';

// Call handling as Yap 4.x stored it: every field a string.
const LEGACY_CALL_HANDLING = {
  volunteer_routing: 'volunteers',
  forced_caller_id: '',
  volunteers_redirect_id: '',
  call_timeout: '20',
  gender_routing: '0',
  call_strategy: '1',
  volunteer_sms_notification: 'no_sms',
  sms_strategy: '2',
  primary_contact: '',
  primary_contact_email: '',
  moh: 'https://twimlets.com/holdmusic?Bucket=com.twilio.music.classical',
  override_en_US_greeting: 'https://example.org/greeting.mp3',
  override_en_US_voicemail_greeting: 'https://example.org/voicemail.mp3',
};

async function storeCallHandling(page, serviceBody, data) {
  const response = await page.request.post(`${CALL_HANDLING}?serviceBodyId=${serviceBody.id}`, {
    headers: { Authorization: `Bearer ${await sessionToken(page)}` },
    data,
  });
  expect(response.ok()).toBeTruthy();
}

async function storedCallHandling(page, serviceBody) {
  const response = await page.request.get(`${CALL_HANDLING}?serviceBodyId=${serviceBody.id}`, {
    headers: { Authorization: `Bearer ${await sessionToken(page)}` },
  });
  return (await response.json()).data?.[0];
}

async function openCallHandling(page, serviceBody) {
  await page.getByRole('link', { name: 'Service Bodies' }).click();
  await page.waitForURL('**/serviceBodies');
  await clickCallHandling(page, serviceBody);
  const dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('heading', { name: `Service Body Call Handling (${serviceBody.id})` })).toBeVisible();
  return dialog;
}

async function clickCallHandling(page, serviceBody) {
  await page.getByRole('row').filter({ hasText: serviceBody.row }).getByRole('button', { name: 'Call Handling' }).click();
}

async function save(dialog) {
  await dialog.getByRole('button', { name: 'Save Changes' }).click();
  await expect(dialog).toHaveCount(0);
}

test.describe('Service Bodies', () => {
  test.beforeAll(() => {
    resetDatabase();
  });

  test('can view service bodies list', async ({ authenticatedPage: page }) => {
    await page.getByRole('link', { name: 'Service Bodies' }).click();
    await page.waitForURL('**/serviceBodies');

    // Wait for the table to load
    await expect(page.locator('table')).toBeVisible();
  });

  test('call handling opens with nothing to save', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, LEGACY_CALL_HANDLING);
    const dialog = await openCallHandling(page, BROOKLYN);
    const saveButton = dialog.getByRole('button', { name: 'Save Changes' });
    await expect(saveButton).toBeDisabled();

    // Putting a value back leaves nothing to save again.
    const timeout = dialog.getByLabel(/^Call Timeout/);
    await timeout.fill('30');
    await expect(saveButton).toBeEnabled();
    await timeout.fill('20');
    await expect(saveButton).toBeDisabled();
  });

  test('call handling opens with nothing to save when nothing is stored', async ({ authenticatedPage: page }) => {
    const dialog = await openCallHandling(page, MANHATTAN);
    await expect(dialog.getByRole('button', { name: 'Save Changes' })).toBeDisabled();
  });

  test('gender routing shows its stored value and can be changed', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, LEGACY_CALL_HANDLING);

    let dialog = await openCallHandling(page, BROOKLYN);
    await expect(dialog.getByLabel('Gender Routing:')).not.toBeChecked();
    await dialog.getByLabel('Gender Routing:').click();
    await save(dialog);
    expect((await storedCallHandling(page, BROOKLYN)).gender_routing).toBe(true);

    dialog = await openCallHandling(page, BROOKLYN);
    await expect(dialog.getByLabel('Gender Routing:')).toBeChecked();
    await dialog.getByLabel('Gender Routing:').click();
    await save(dialog);
    expect((await storedCallHandling(page, BROOKLYN)).gender_routing).toBe(false);
  });

  for (const stored of ['1', 1, true]) {
    test(`gender routing stored as ${JSON.stringify(stored)} shows as on`, async ({ authenticatedPage: page }) => {
      await storeCallHandling(page, BROOKLYN, { ...LEGACY_CALL_HANDLING, gender_routing: stored });
      const dialog = await openCallHandling(page, BROOKLYN);
      await expect(dialog.getByLabel('Gender Routing:')).toBeChecked();
    });
  }

  test('greeting URLs can be edited and removed', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, LEGACY_CALL_HANDLING);

    let dialog = await openCallHandling(page, BROOKLYN);
    await expect(dialog.getByLabel(/^Recorded Greeting/)).toHaveValue(LEGACY_CALL_HANDLING.override_en_US_greeting);
    await dialog.getByLabel(/^Recorded Greeting/).fill('https://example.org/new.mp3');
    await dialog.getByLabel(/^Voicemail Greeting/).fill('');
    await save(dialog);
    expect(await storedCallHandling(page, BROOKLYN)).toMatchObject({
      override_en_US_greeting: 'https://example.org/new.mp3',
      override_en_US_voicemail_greeting: '',
    });

    dialog = await openCallHandling(page, BROOKLYN);
    await expect(dialog.getByLabel(/^Voicemail Greeting/)).toHaveValue('');
    await dialog.getByLabel(/^Recorded Greeting/).fill('');
    await save(dialog);
    expect((await storedCallHandling(page, BROOKLYN)).override_en_US_greeting).toBe('');
  });

  test('every other text field can be edited', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, LEGACY_CALL_HANDLING);
    const edits = {
      forced_caller_id: '+15005550123',
      call_timeout: '45',
      primary_contact: '+15005550124',
      primary_contact_email: 'chair@example.org',
      moh: 'https://example.org/hold.mp3',
    };

    let dialog = await openCallHandling(page, BROOKLYN);
    for (const [field, value] of Object.entries(edits)) {
      await dialog.locator(`#${field}`).fill(value);
    }
    await save(dialog);
    expect(await storedCallHandling(page, BROOKLYN)).toMatchObject(edits);

    await storeCallHandling(page, BROOKLYN, { ...LEGACY_CALL_HANDLING, volunteer_routing: 'volunteers_redirect' });
    dialog = await openCallHandling(page, BROOKLYN);
    await dialog.locator('#volunteers_redirect_id').fill('1008');
    await save(dialog);
    expect((await storedCallHandling(page, BROOKLYN)).volunteers_redirect_id).toBe('1008');
  });

  test('strategies stored as numbers, and missing or null fields, load', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, {
      volunteer_routing: 'volunteers', call_strategy: 3, moh: null, volunteer_sms_notification: null,
    });
    const dialog = await openCallHandling(page, BROOKLYN);
    await expect(dialog.getByText('Blasting, Then Voicemail')).toBeVisible();
    await expect(dialog.getByText('No SMS')).toBeVisible();
    // Only shown for strategies that end in voicemail.
    await expect(dialog.getByLabel(/^Voicemail Greeting/)).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Save Changes' })).toBeDisabled();
  });

  test('a failed load offers nothing to save', async ({ authenticatedPage: page }) => {
    await page.route(`**${CALL_HANDLING}?*`, (route) => route.fulfill({ status: 500, json: {} }));
    const dialog = await openCallHandling(page, BROOKLYN);
    await expect(dialog.getByText('Could not load the call handling settings.')).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Save Changes' })).toHaveCount(0);
  });

  test('a failed save keeps the changes', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, LEGACY_CALL_HANDLING);
    const dialog = await openCallHandling(page, BROOKLYN);
    await page.route(`**${CALL_HANDLING}?*`, (route) => route.fulfill({ status: 500, json: {} }));
    await dialog.getByLabel(/^Recorded Greeting/).fill('https://example.org/new.mp3');
    await dialog.getByRole('button', { name: 'Save Changes' }).click();
    await expect(dialog.getByText('Could not save the call handling settings.')).toBeVisible();
    await expect(dialog.getByLabel(/^Recorded Greeting/)).toHaveValue('https://example.org/new.mp3');

    await page.unroute(`**${CALL_HANDLING}?*`);
    await save(dialog);
    expect((await storedCallHandling(page, BROOKLYN)).override_en_US_greeting).toBe('https://example.org/new.mp3');
  });

  test('a slow response for another service body is ignored', async ({ authenticatedPage: page }) => {
    await storeCallHandling(page, BROOKLYN, LEGACY_CALL_HANDLING);
    let release;
    const held = new Promise((resolve) => { release = resolve; });
    await page.route(`**${CALL_HANDLING}?serviceBodyId=${BROOKLYN.id}`, async (route) => {
      await held;
      await route.continue();
    });

    await page.getByRole('link', { name: 'Service Bodies' }).click();
    await page.waitForURL('**/serviceBodies');
    await clickCallHandling(page, BROOKLYN);
    await expect(page.getByRole('dialog').getByText('Loading...')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);

    const dialog = await openCallHandling(page, MANHATTAN);
    const late = page.waitForResponse((r) => r.url().includes(`serviceBodyId=${BROOKLYN.id}`));
    release();
    await (await late).finished();
    await page.waitForTimeout(250);
    await expect(dialog.getByLabel(/^Recorded Greeting/)).toHaveValue('');
    await expect(dialog.getByText('Helpline Field Number')).toBeVisible();
  });
});
