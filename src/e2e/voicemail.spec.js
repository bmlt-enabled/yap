import { test, expect, resetDatabase } from './fixtures/auth.js';
import { BROOKLYN, HIDDEN_VOICEMAIL, MANHATTAN, VOICEMAILS } from './fixtures/seed.js';

// The e2e server runs with TWILIO_FAKE_MODE=true: recording deletes and /media
// fetches are recorded in the database instead of going to Twilio, and
// /fake-twilio/requests lists them.

async function openVoicemail(page, serviceBody = BROOKLYN) {
  await page.getByRole('link', { name: 'Service Bodies' }).click();
  await page.waitForURL('**/serviceBodies');

  const loaded = page.waitForResponse((r) => r.url().includes('/api/v1/voicemail?') && r.ok());
  await page.getByRole('row').filter({ hasText: serviceBody.row }).getByRole('button', { name: 'Voicemail' }).click();
  await loaded;

  const dialog = page.getByRole('dialog');
  await expect(dialog.getByRole('heading', { name: `Voicemail for ${serviceBody.name}` })).toBeVisible();
  return dialog;
}

function voicemailRow(dialog, voicemail) {
  return dialog.getByRole('row').filter({ hasText: voicemail.callsid });
}

async function fakeTwilioRequests(request, resource) {
  const response = await request.get(`/fake-twilio/requests?resource=${resource}`);
  expect(response.ok()).toBeTruthy();
  return (await response.json()).requests;
}

test.describe('Voicemail', () => {
  test.beforeAll(() => {
    resetDatabase();
  });

  test('lists the service body voicemails', async ({ authenticatedPage: page }) => {
    const dialog = await openVoicemail(page);

    for (const voicemail of VOICEMAILS) {
      const row = voicemailRow(dialog, voicemail);
      await expect(row).toContainText(voicemail.from);
      await expect(row).toContainText(voicemail.pin);
      await expect(row.getByRole('button', { name: 'Play' })).toBeVisible();
    }
    await expect(dialog.getByRole('button', { name: 'Delete selected' })).toBeDisabled();
    // Nothing in Brooklyn is only hidden.
    await expect(dialog.getByRole('button', { name: 'Restore hidden voicemails' })).toHaveCount(0);
  });

  test('restores voicemails an earlier Yap only hid', async ({ authenticatedPage: page }) => {
    const dialog = await openVoicemail(page, MANHATTAN);
    await expect(dialog.getByText('No voicemails found')).toBeVisible();
    await expect(dialog.getByRole('alert')).toContainText('1 voicemail was only hidden by an earlier version of Yap');

    page.once('dialog', (confirm) => {
      expect(confirm.message()).toContain('Restore 1 hidden voicemail to this list?');
      confirm.accept();
    });
    const restored = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/api/v1/voicemail/restore'));
    await dialog.getByRole('button', { name: 'Restore hidden voicemails' }).click();
    expect(await (await restored).json()).toEqual({ restored: 1 });

    await expect(dialog.getByRole('button', { name: 'Restore hidden voicemails' })).toHaveCount(0);
    await expect(dialog.getByRole('alert')).toContainText('Restored 1 hidden voicemail.');
    await expect(voicemailRow(dialog, HIDDEN_VOICEMAIL)).toHaveCount(1);
  });

  test('Play opens the recording through the signed /media proxy', async ({ authenticatedPage: page, request }) => {
    const [voicemail] = VOICEMAILS;
    const dialog = await openVoicemail(page);

    const popupPromise = page.waitForEvent('popup');
    await voicemailRow(dialog, voicemail).getByRole('button', { name: 'Play' }).click();
    const popup = await popupPromise;
    const mediaUrl = new URL(popup.url());
    await popup.close();

    expect(mediaUrl.pathname).toBe('/media');
    expect(mediaUrl.searchParams.get('recording')).toContain(`/Recordings/${voicemail.recording}`);
    expect(mediaUrl.searchParams.get('signature')).toBeTruthy();

    const audio = await request.get(mediaUrl.toString());
    expect(audio.status()).toBe(200);
    expect(audio.headers()['content-type']).toBe('audio/mpeg');

    // The proxy fetched the .mp3 rendition of that recording from "Twilio".
    const fetched = await fakeTwilioRequests(request, 'recordings.media');
    expect(fetched.map((r) => r.url)).toContain(`${mediaUrl.searchParams.get('recording')}.mp3`);

    // The link only works with its signature.
    const tampered = new URL(mediaUrl);
    tampered.searchParams.set('recording', mediaUrl.searchParams.get('recording').replace(voicemail.recording, 'RE0000'));
    expect((await request.get(tampered.toString())).status()).toBe(403);
  });

  test('deletes a single voicemail', async ({ authenticatedPage: page, request }) => {
    const [voicemail, ...rest] = VOICEMAILS;
    const dialog = await openVoicemail(page);

    page.once('dialog', (confirm) => confirm.accept());
    const deleted = page.waitForResponse((r) => r.request().method() === 'DELETE' && r.url().includes(`/api/v1/voicemail/${voicemail.callsid}`));
    // Play, then Delete; the icons carry no accessible name of their own.
    await voicemailRow(dialog, voicemail).getByRole('button').last().click();
    expect((await deleted).ok()).toBeTruthy();

    await expect(dialog.getByRole('alert')).toContainText('Voicemail recording permanently deleted from Twilio');
    await expect(voicemailRow(dialog, voicemail)).toHaveCount(0);
    for (const other of rest) {
      await expect(voicemailRow(dialog, other)).toHaveCount(1);
    }

    const twilioDeletes = await fakeTwilioRequests(request, 'recordings.delete');
    expect(twilioDeletes.map((r) => r.url)).toEqual([expect.stringContaining(`/Recordings/${voicemail.recording}.json`)]);
  });

  test('bulk deletes the selected voicemails', async ({ authenticatedPage: page, request }) => {
    const remaining = VOICEMAILS.slice(1);
    const dialog = await openVoicemail(page);
    await expect(voicemailRow(dialog, remaining[0])).toHaveCount(1);

    await dialog.getByRole('checkbox', { name: 'Select all voicemails' }).check();
    for (const voicemail of remaining) {
      await expect(dialog.getByRole('checkbox', { name: `Select voicemail ${voicemail.callsid}` })).toBeChecked();
    }

    page.once('dialog', (confirm) => {
      expect(confirm.message()).toContain(`Permanently delete ${remaining.length} voicemail recordings`);
      confirm.accept();
    });
    await dialog.getByRole('button', { name: 'Delete selected' }).click();

    await expect(dialog.getByRole('alert')).toContainText('Voicemail recordings permanently deleted from Twilio');
    await expect(dialog.getByText('No voicemails found')).toBeVisible();

    const twilioDeletes = (await fakeTwilioRequests(request, 'recordings.delete')).map((r) => r.url);
    for (const voicemail of remaining) {
      expect(twilioDeletes).toContainEqual(expect.stringContaining(`/Recordings/${voicemail.recording}.json`));
    }
  });

  test('deleted voicemails stay gone after a reload', async ({ authenticatedPage: page }) => {
    await page.reload();
    const dialog = await openVoicemail(page);
    await expect(dialog.getByText('No voicemails found')).toBeVisible();
  });
});

// These mock the voicemail API, so they leave the seeded database alone.
test.describe('Voicemail timeouts on large service bodies (#1708)', () => {
  function fakeVoicemails(count) {
    return Array.from({ length: count }, (_, i) => ({
      callsid: `CAbatch${String(i).padStart(27, '0')}`,
      pin: null,
      from_number: '+15551110000',
      to_number: '+15552220000',
      event_time: '2026-12-08T12:00:00Z',
      meta: null,
    }));
  }

  test('Delete selected sends the selection in batches of 25', async ({ authenticatedPage: page }) => {
    let voicemails = fakeVoicemails(60);
    await page.route('**/api/v1/voicemail?*', (route) => route.fulfill({
      json: { data: voicemails, hidden_count: 0 },
    }));
    const batches = [];
    let releaseLastBatch;
    const lastBatchHeld = new Promise((resolve) => { releaseLastBatch = resolve; });
    await page.route('**/api/v1/voicemail/delete?*', async (route) => {
      const { callsids } = route.request().postDataJSON();
      batches.push(callsids);
      if (batches.length === 3) {
        await lastBatchHeld;
      }
      voicemails = voicemails.filter((v) => !callsids.includes(v.callsid));
      await route.fulfill({ json: { deleted: callsids, failed: [] } });
    });

    const dialog = await openVoicemail(page);
    await dialog.getByRole('checkbox', { name: 'Select all voicemails' }).check();
    page.once('dialog', (confirm) => confirm.accept());
    await dialog.getByRole('button', { name: 'Delete selected' }).click();

    await expect(dialog.getByRole('status')).toHaveText('Deleting 50 of 60...');
    await expect(dialog.getByRole('button', { name: 'Delete selected' })).toBeDisabled();
    releaseLastBatch();

    await expect(dialog.getByRole('alert')).toContainText('Voicemail recordings permanently deleted from Twilio');
    await expect(dialog.getByText('No voicemails found')).toBeVisible();
    expect(batches.map((b) => b.length)).toEqual([25, 25, 10]);
    expect(new Set(batches.flat()).size).toBe(60);
  });

  test('a restore that times out reloads the list instead of only failing', async ({ authenticatedPage: page }) => {
    let restored = false;
    const hidden = fakeVoicemails(1);
    await page.route('**/api/v1/voicemail?*', (route) => route.fulfill({
      json: restored ? { data: hidden, hidden_count: 0 } : { data: [], hidden_count: 1 },
    }));
    await page.route('**/api/v1/voicemail/restore?*', (route) => {
      // The server finished the restore, but the proxy gave up waiting.
      restored = true;
      return route.fulfill({ status: 504, body: 'Gateway Timeout' });
    });

    const dialog = await openVoicemail(page);
    page.once('dialog', (confirm) => confirm.accept());
    await dialog.getByRole('button', { name: 'Restore hidden voicemails' }).click();

    await expect(dialog.getByRole('alert').filter({ hasText: 'The restore took too long to answer' })).toBeVisible();
    await expect(voicemailRow(dialog, hidden[0])).toHaveCount(1);
    await expect(dialog.getByRole('button', { name: 'Restore hidden voicemails' })).toHaveCount(0);
  });
});
