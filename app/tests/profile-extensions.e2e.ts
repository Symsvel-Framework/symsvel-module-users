import { expect, test } from '@playwright/test';

const tokens = { access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer' };

for (const enabled of [false, true]) {
  test('real Mails optional profile tab: enabled=' + enabled, async ({ page }) => {
    await page.route('**/apiopen/auth/browser/refresh?*', route => route.fulfill({ json: tokens }));
    await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
    await page.route('**/api/users/profile?*', route => route.fulfill({ json: { data: {
      id: 7, email: 'profile@example.test', language: 'en', email_verified: true, has_local_password: true
    } } }));
    await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
    let probes = 0;
    await page.route('**/api/mails/templates?*', async route => {
      probes++;
      expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + tokens.access_token);
      return enabled
        ? route.fulfill({ json: { data: [], appearanceLocales: ['en', 'fr'], customTransportEnabled: false } })
        : route.fulfill({ status: 403, json: { error: { code: 'app_customization_disabled' } } });
    });
    let writes = 0;
    await page.route('**/api/mails/sender?*', route => {
      if (route.request().method() !== 'GET') writes++;
      return route.fulfill({ json: { data: { customization: null, revision: null, verified: false } } });
    });
    await page.goto('/profile?tab=mails');
    await expect.poll(() => probes).toBeGreaterThan(0);
    const link = page.getByRole('link', { name: 'Emails', exact: true });
    const panel = page.locator('[data-profile-extension="mails"]');
    if (!enabled) {
      await expect(page.locator('[data-profile-details]')).toBeVisible();
      await expect(link).toHaveCount(0);
      await expect(panel).toHaveCount(0);
      return;
    }
    await expect(link).toBeVisible();
    await expect(link).toHaveAttribute('aria-current', 'page');
    await expect(panel).toBeVisible();
    await panel.getByLabel('Sender name').fill('Unsaved shop');
    // A client-side navigation can dispatch its confirm after locator.click()
    // resolves. Keep one handler and wait until each dialog is actually handled.
    const handled: string[] = [];
    let accept = false;
    page.on('dialog', async dialog => {
      const type = dialog.type();
      if (accept && handled.length === 1) await dialog.accept();
      else await dialog.dismiss();
      handled.push(type);
    });
    await page.getByRole('link', { name: 'Security', exact: true }).click();
    await expect.poll(() => [...handled]).toEqual(['confirm']);
    await expect(page).toHaveURL(/\/profile\?tab=mails$/);
    await expect(panel.getByLabel('Sender name')).toHaveValue('Unsaved shop');
    accept = true;
    await page.getByRole('link', { name: 'Security', exact: true }).click();
    await expect.poll(() => [...handled]).toEqual(['confirm', 'confirm']);
    await expect(page).toHaveURL(/\/profile\?tab=security$/);
    await expect(page.locator('[data-profile-password]')).toBeVisible();
    await expect(panel).toHaveCount(0);
    await link.click();
    await expect(panel.getByLabel('Sender name')).toHaveValue('');
    expect(writes).toBe(0);
  });
}


test('transport-only Mails capability is available in the actual profile host', async ({ page }) => {
  await page.route('**/apiopen/auth/browser/refresh?*', route => route.fulfill({ json: tokens }));
  await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
  await page.route('**/api/users/profile?*', route => route.fulfill({ json: { data: {
    id: 7, email: 'profile@example.test', language: 'en', email_verified: true, has_local_password: true
  } } }));
  await page.route('**/api/users/profile/avatar', route => route.fulfill({ json: { data: null } }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
  await page.route('**/api/mails/templates?*', async route => {
    expect((await route.request().allHeaders()).authorization).toBe('Bearer ' + tokens.access_token);
    return route.fulfill({ json: { data: [], appearanceLocales: [], customTransportEnabled: true } });
  });
  await page.route('**/api/mails/sender?*', route => route.fulfill({ json: { data: { customization: null, revision: null, verified: false } } }));
  await page.route('**/api/mails/transport?*', route => route.fulfill({ json: { data: {
    configuration: null, revision: null, unreadable: false, qualified: false, selected: false, active: false
  } } }));
  await page.route('**/api/mails/transport/providers?*', route => route.fulfill({ json: { data: [] } }));
  await page.goto('/profile');
  await page.getByRole('link', { name: 'Emails', exact: true }).click();
  const panel = page.locator('[data-profile-extension="mails"]');
  await expect(panel.getByLabel('Sender email address')).toBeVisible();
  await expect(panel.getByRole('button', { name: 'Appearance', exact: true })).toHaveCount(0);
  await expect(panel.getByRole('button', { name: 'Templates', exact: true })).toHaveCount(0);
  await panel.getByRole('button', { name: 'Transport', exact: true }).click();
  await expect(panel.getByLabel('Transport choice')).toHaveValue('default');
});
