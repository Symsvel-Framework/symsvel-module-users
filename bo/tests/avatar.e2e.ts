import { expect, test } from '@playwright/test';

const tokens = { access_token: 'a'.repeat(43), expires_at: '2099-01-01T00:00:00+00:00', token_type: 'Bearer' };
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLttAAAAABJRU5ErkJggg==', 'base64');
type Item = { id: string; originalName: string; mimeType: string; size: number; visibility: 'private' };

test('BO manages each private avatar independently using native Documents components', async ({ page }) => {
  const users = [12, 34, 56].map(id => ({
    id, email: id + '@example.test', language: 'fr', enabled: id !== 56, email_verified: true, created_at: '2026-12-01',
    anonymized_at: id === 56 ? '2026-12-02' : null
  }));
  const avatars = new Map<number, Item>();
  avatars.set(34, { id: 'b'.repeat(32), originalName: 'other.png', mimeType: 'image/png', size: png.length, visibility: 'private' });
  let deny = true;
  let mutations = 0;
  await page.route('**/apibo/auth/browser/refresh?*', route => route.fulfill({ json: tokens }));
  await page.route('**/apibo/auth/me?*', route => route.fulfill({ json: { id: 7, context: 'bo' } }));
  await page.route('**/apibo/users?*', route => route.fulfill({ json: { data: users } }));
  await page.route('**/apibo/languages/account-options?*', route => route.fulfill({ json: { data: [{ iso_code: 'fr', name: 'Français', primary: true }] } }));
  await page.route('**/apibo/users/*/avatar**', async route => {
    const req = route.request();
    const url = new URL(req.url());
    const owner = Number(url.pathname.split('/')[3]);
    expect([12, 34]).toContain(owner);
    expect(url.search).toBe('');
    expect((await req.allHeaders()).authorization).toBe('Bearer ' + tokens.access_token);
    if (url.pathname.endsWith('/preview')) return route.fulfill({ body: png, contentType: 'image/png' });
    if (req.method() === 'POST' || req.method() === 'DELETE') {
      if (deny) return route.fulfill({ status: 403, json: { error: { code: 'forbidden' } } });
      mutations++;
      if (req.method() === 'POST') {
        expect((await req.allHeaders())['content-type']).toContain('multipart/form-data; boundary=');
        expect(req.postData()).toContain('name="file"');
        expect(req.postData()).not.toContain('name="user_id"');
        avatars.set(owner, { id: 'a'.repeat(32), originalName: 'new.png', mimeType: 'image/png', size: png.length, visibility: 'private' });
      } else avatars.delete(owner);
    }
    return route.fulfill({ json: { data: avatars.get(owner) ?? null } });
  });

  await page.goto('/users');
  await expect(page.locator('.users .bo-panel')).toHaveCSS('border-radius', '6px');
  const first = page.getByRole('row').filter({ hasText: '12@example.test' });
  const second = page.getByRole('row').filter({ hasText: '34@example.test' });
  const neutral = page.getByRole('row').filter({ hasText: '56@example.test' });
  await expect(neutral.getByRole('button', { name: 'Photo de profil' })).toBeDisabled();
  await first.getByRole('button', { name: 'Photo de profil' }).click();
  const panel = page.locator('[data-bo-avatar]');
  await expect(panel).toContainText('Aucune photo de profil.');
  await expect(panel).toHaveCSS('gap', '12px');
  await panel.locator('input[type=file]').setInputFiles({ name: 'new.png', mimeType: 'image/png', buffer: png });
  await panel.getByRole('button', { name: 'Téléverser', exact: true }).click();
  await expect(panel).toContainText('Action non autorisée.');
  expect(mutations).toBe(0);
  deny = false;
  await panel.getByRole('button', { name: 'Téléverser', exact: true }).click();
  await expect(panel.locator('img')).toHaveAttribute('src', /^blob:/);
  await expect(panel.locator('img')).toHaveAttribute('alt', 'new.png');
  page.once('dialog', dialog => dialog.accept());
  await panel.getByRole('button', { name: 'Supprimer la photo' }).click();
  await expect(panel.locator('img')).toHaveCount(0);
  await expect(panel).toContainText('Photo supprimée.');
  await page.getByRole('button', { name: 'Fermer' }).click();
  await second.getByRole('button', { name: 'Photo de profil' }).click();
  await expect(panel.locator('img')).toHaveAttribute('alt', 'other.png');
  expect(mutations).toBe(2);
  expect(avatars.get(34)?.originalName).toBe('other.png');
});
