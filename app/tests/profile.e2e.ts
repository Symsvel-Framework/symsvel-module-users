import { expect, test } from '@playwright/test';

const tokens = {
  access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer'
};

for (const multiple of [false, true]) {
  test('profile shell and language selector: multiple=' + multiple, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    let refreshes = 0;
    await page.route('**/apiopen/auth/browser/login?*', route => route.fulfill({
      json: tokens, headers: { 'Set-Cookie': 'symsvel-app-refresh-local=profile-qa; HttpOnly; SameSite=Strict; Path=/' }
    }));
    await page.route('**/apiopen/auth/browser/refresh?*', async route => {
      refreshes++;
      expect((await route.request().allHeaders()).cookie).toContain('symsvel-app-refresh-local=profile-qa');
      return route.fulfill({ json: tokens });
    });
    await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
    
    await page.route('**/api/users/profile/avatar', route => route.fulfill({ json: { data: null } }));
    await page.route('**/api/users/profile?*', route => route.fulfill({ json: { data: { id: 7, email: 'profile@example.test', language: 'en', email_verified: true } } }));
    await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: multiple ? [{ iso_code: 'fr', name: 'Français', primary: false}, { iso_code: 'en', name: 'English', primary: true}] : [{ iso_code: 'en', name: 'English', primary: true }] } }));
    await page.goto('/login');
    await page.getByLabel('Email address').fill('profile@example.test');
    await page.getByLabel('Password').fill('correct-password-123');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL(/\/dashboard$/);
    await expect(page.locator('.bo-shell')).toBeVisible();
    await page.locator('[data-app-shell]').evaluate(el => el.setAttribute('data-shell-test', 'persistent'));
    await page.getByRole('link', { name: 'My profile' }).click();
    await expect(page).toHaveURL(/\/profile$/);
    await expect(page.locator('.bo-shell')).toBeVisible();
    await expect(page.locator('[data-app-shell]')).toHaveAttribute('data-shell-test', 'persistent');
    const details = page.locator('[data-profile-details]');
    const password = page.locator('[data-profile-password]');
    await expect(details).toContainText('profile@example.test');
    await expect(password).toHaveCount(0);
    await expect(page.locator('[data-profile-language]')).toHaveCount(multiple ? 1 : 0);
    await expect(page.getByRole('link', { name: 'Consents' })).toHaveCount(0);
    // Exercise a real client-side deep link without remounting the shell.
    await page.locator('.profile-tabs').evaluate(nav => {
      const link = document.createElement('a');
      link.href = '/profile?tab=consents';
      link.textContent = 'QA consent deep link';
      nav.appendChild(link);
    });
    await page.getByRole('link', { name: 'QA consent deep link' }).click();
    await expect(page).toHaveURL(/\/profile\?tab=consents$/);
    await expect(page.locator('[data-app-shell]')).toHaveAttribute('data-shell-test', 'persistent');
    await expect(details).toBeVisible();
    await expect(page.locator('[data-profile-consents]')).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Consents' })).toHaveCount(0);
    await page.getByRole('link', { name: 'QA consent deep link' }).evaluate(el => el.remove());
    await page.getByRole('link', { name: 'Security' }).click();
    await expect(page).toHaveURL(/\/profile\?tab=security$/);
    await expect(password).toBeVisible();
    await expect(details).toHaveCount(0);
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(password).toBeVisible();
    await page.getByRole('link', { name: 'Personal information' }).click();
    await expect(details).toBeVisible();
    await expect(page.locator('[data-app-shell]')).toHaveAttribute('data-shell-test', 'persistent');
    await page.reload();
    await expect(page).toHaveURL(/\/profile$/);
    await expect(details).toContainText('profile@example.test');
    expect(refreshes).toBe(1);
  });
}

test('external account sets first password through native recovery without the current password or logout', async ({ page }) => {
  let resetRequests = 0;
  let logoutRequests = 0;
  await page.route('**/api/users/profile/avatar', route => route.fulfill({ json: { data: null } }));
  await page.route('**/apiopen/auth/browser/refresh?*', route => route.fulfill({ json: tokens }));
  await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 8, context: 'app' } }));
  await page.route('**/api/users/profile?*', route => route.fulfill({
    json: { data: { id: 8, email: 'external@example.test', language: 'en', email_verified: true, has_local_password: false } }
  }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
  await page.route('**/apiopen/auth/browser/logout?*', route => {
    logoutRequests++;
    return route.fulfill({ status: 204 });
  });
  await page.route('**/apiopen/auth/password-reset/request?*', async route => {
    resetRequests++;
    expect(route.request().postDataJSON()).toEqual({ email: 'external@example.test', locale: 'en' });
    expect((await route.request().allHeaders()).authorization).toBeUndefined();
    return route.fulfill({ status: 202, json: { status: 'accepted' } });
  });
  await page.goto('/profile?tab=security');
  const panel = page.locator('[data-profile-password]');
  await expect(panel.getByRole('heading', { name: 'Set my password' })).toBeVisible();
  await expect(panel.getByLabel('Current password')).toHaveCount(0);
  await panel.getByRole('button', { name: 'Send a link to set my password' }).click();
  await expect(panel.getByRole('status')).toContainText('If your request was accepted');
  await expect(page).toHaveURL(/\/profile\?tab=security$/);
  expect(resetRequests).toBe(1);
  expect(logoutRequests).toBe(0);
});


test('private profile photo uses native Documents upload, blob preview, replacement and removal', async ({ page }) => {
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', 'base64');
  type Item = { id: string; originalName: string; mimeType: string; size: number; visibility: 'private' };
  let avatar: Item | null = null;
  let uploads = 0;
  let previews = 0;
  let deletes = 0;
  await page.route('**/apiopen/auth/browser/refresh?*', route => route.fulfill({ json: tokens }));
  await page.route('**/api/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'app' } }));
  await page.route('**/api/users/profile?*', route => route.fulfill({ json: { data: { id: 7, email: 'profile@example.test', language: 'en', email_verified: true } } }));
  await page.route('**/apiopen/languages?*', route => route.fulfill({ json: { data: [{ iso_code: 'en', name: 'English', primary: true }] } }));
  await page.route('**/api/users/profile/avatar**', async route => {
    const req = route.request();
    expect(new URL(req.url()).search).toBe('');
    expect((await req.allHeaders()).authorization).toBe('Bearer ' + tokens.access_token);
    if (req.url().endsWith('/preview')) {
      previews++;
      expect(avatar).not.toBeNull();
      return route.fulfill({ body: png, contentType: 'image/png', headers: { 'Cache-Control': 'no-store' } });
    }
    if (req.method() === 'POST') {
      uploads++;
      expect((await req.allHeaders())['content-type']).toContain('multipart/form-data; boundary=');
      expect(req.postData()).toContain('name="file"');
      expect(req.postData()).not.toContain('name="user_id"');
      avatar = { id: String(uploads).repeat(32), originalName: 'avatar-' + uploads + '.png', mimeType: 'image/png', size: png.length, visibility: 'private' };
    } else if (req.method() === 'DELETE') {
      deletes++;
      avatar = null;
    }
    return route.fulfill({ json: { data: avatar } });
  });

  await page.goto('/profile');
  const panel = page.locator('[data-profile-avatar]');
  const topbar = page.locator('[data-account-avatar]');
  await expect(panel).toContainText('No profile photo.');
  await expect(topbar.locator('svg')).toBeVisible();
  await expect(panel.getByRole('button', { name: 'Upload', exact: true })).toHaveCSS('border-radius', '9px');
  for (const index of [1, 2]) {
    await panel.locator('input[type=file]').setInputFiles({ name: 'avatar-' + index + '.png', mimeType: 'image/png', buffer: png });
    await panel.getByRole('button', { name: 'Upload', exact: true }).click();
    await expect(panel.locator('img')).toHaveAttribute('src', /^blob:/);
    await expect(panel.locator('img')).toHaveAttribute('alt', 'avatar-' + index + '.png');
    await expect(topbar.locator('img')).toHaveAttribute('src', /^blob:/);
  }
  expect(uploads).toBe(2);
  expect(previews).toBeGreaterThanOrEqual(4);
  await expect(panel.getByRole('button', { name: 'Remove photo' })).toHaveCSS('border-radius', '9px');
  await panel.getByRole('button', { name: 'Remove photo' }).click();
  await expect(panel.locator('img')).toHaveCount(0);
  await expect(panel).toContainText('Profile photo removed.');
  await expect(topbar.locator('img')).toHaveCount(0);
  await expect(topbar.locator('svg')).toBeVisible();
  expect(deletes).toBe(1);
  await page.reload();
  await expect(panel).toContainText('No profile photo.');
  await expect(topbar.locator('svg')).toBeVisible();
});
