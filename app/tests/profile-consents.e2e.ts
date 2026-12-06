import { expect, test } from '@playwright/test';

test('profile uses the single GDPR runtime and supports independent dated consents without floating controls', async ({ page }) => {
  const credential = 'a'.repeat(64) + '.' + 'b'.repeat(64);
  let reads = 0;
  let writes = 0;
  let grantedA = true;
  let grantedB = false;
  const dateA = '2026-11-27T14:00:00+00:00';
  const dateB = '2026-11-28T15:00:00+00:00';
  const tokens = {
    access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer'
  };
  const state = () => ({ enabled: true, complete: true, version: (writes + 1).toString(16).padStart(32, '0'), expires_at: '2099-01-01T00:00:00Z', purposes: [{ subject: 'tracker-example', revision: 1, name: 'Example', purpose: 'Audience', description: 'Description', privacy_url: 'https://example.invalid/privacy', decided: true, granted: grantedA, accepted_at: grantedA ? dateA : null }, { subject: 'tracker-other', revision: 1, name: 'Other tracker', purpose: 'Statistics', description: 'Description', privacy_url: 'https://example.invalid/privacy', decided: true, granted: grantedB, accepted_at: grantedB ? dateB : null }] });
  await page.addInitScript(token => localStorage.setItem('symsvel.gdpr.app', token), credential);
  await page.route('**/apiopen/project', route => route.fulfill({ json: { data: { name: 'GDPR CT' } } }));
  let refreshes = 0;
  await page.route('**/apiopen/auth/browser/login?*', route => route.fulfill({
    json: tokens, headers: { 'Set-Cookie': 'symsvel-app-refresh-local=consent-qa; HttpOnly; SameSite=Strict; Path=/' }
  }));
  await page.route('**/apiopen/auth/browser/refresh?*', async route => {
    refreshes++;
    expect((await route.request().allHeaders()).cookie).toContain('symsvel-app-refresh-local=consent-qa');
    return route.fulfill({ json: tokens });
  });
  await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
  await page.route('**/api/users/profile?*', route => route.fulfill({ json: { data: { id: 7, email: 'profile@example.test', language: 'en', email_verified: true } } }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
  await page.route('**/apiopen/gdpr/app/consent/state', route => {
    reads++;
    expect(route.request().headers()['authorization']).toBe('Bearer ' + credential);
    return route.fulfill({ json: { data: state() } });
  });
  await page.route('**/apiopen/gdpr/app/consent', route => {
    writes++;
    const choices = route.request().postDataJSON().choices;
    grantedA = choices['tracker-example'].granted;
    grantedB = choices['tracker-other'].granted;
    expect(choices['tracker-example']).not.toHaveProperty('accepted_at');
    return route.fulfill({ json: { data: state() } });
  });
  await page.goto('/login');
  await expect(page.getByRole('button', { name: /Cookie preferences|Préférences cookies/ })).toBeVisible();
  await page.getByLabel('Email address').fill('profile@example.test');
  await page.getByLabel('Password').fill('correct-password-123');
  await page.getByRole('button', { name: 'Sign in' }).click();
  await expect(page).toHaveURL(/\/dashboard$/);
  await page.getByRole('link', { name: 'My profile' }).click();
  await page.getByRole('link', { name: 'Consents' }).click();
  await expect(page.locator('[data-profile-consents]')).toBeVisible();
  const granted = page.locator('[data-consents-granted]');
  const notGranted = page.locator('[data-consents-not-granted]');
  const trackerA = '[data-consent-subject="tracker-example"]';
  const trackerB = '[data-consent-subject="tracker-other"]';
  await expect(granted.locator(trackerA).locator('time')).toHaveAttribute('datetime', dateA);
  await expect(notGranted.locator(trackerB)).toBeVisible();
  await expect(page.locator('.profile-page a[href$="/dashboard"]')).toHaveCount(0);
  await expect(page.locator('.bo-sidebar a[href$="/dashboard"]')).toBeVisible();
  await expect(page.locator('.privacy-footer')).toHaveCount(0);
  await expect(page.locator('.consent-panel.floating')).toHaveCount(0);
  await notGranted.locator(trackerB).getByRole('button', { name: /Accept|Accepter/ }).click();
  await expect(granted.locator(trackerB).locator('time')).toHaveAttribute('datetime', dateB);
  await expect(granted.locator(trackerA).locator('time')).toHaveAttribute('datetime', dateA);
  await expect(granted.locator(trackerA).getByRole('button')).toBeEnabled();
  await granted.locator(trackerA).getByRole('button', { name: /Withdraw consent|Retirer mon consentement/ }).click();
  await expect(notGranted.locator(trackerA)).toBeVisible();
  await expect(granted.locator(trackerB).locator('time')).toHaveAttribute('datetime', dateB);
  expect(writes).toBe(2);
  expect(grantedA).toBe(false);
  expect(grantedB).toBe(true);
  expect(reads).toBe(1);
  await page.getByRole('link', { name: 'Security' }).click();
  await expect(page.locator('[data-profile-password]')).toBeVisible();
  await expect(page.locator('.consent-panel')).toHaveCount(0);
  await page.getByRole('link', { name: 'Consents' }).click();
  await expect(notGranted.locator(trackerA)).toBeVisible();
  await expect(granted.locator(trackerB).locator('time')).toHaveAttribute('datetime', dateB);
  expect(reads).toBe(1);
  await page.reload();
  await expect(page).toHaveURL(/\/profile\?tab=consents$/);
  await expect(notGranted.locator(trackerA)).toBeVisible();
  await expect(granted.locator(trackerB).locator('time')).toHaveAttribute('datetime', dateB);
  expect(refreshes).toBe(1);
  expect(reads).toBe(2);
});
