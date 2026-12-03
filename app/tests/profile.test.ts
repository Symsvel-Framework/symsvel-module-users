import { describe, expect, it } from 'vitest';
import { appProfileCopy } from '../src/lib/modules/users/profile';

describe('App personal profile translations', () => {
  it('supplies the same field contract for both locales', () => {
    expect(appProfileCopy('fr').title).toBe('Mon profil');
    expect(appProfileCopy('en').title).toBe('My profile');
    expect(appProfileCopy('es-ES').title).toBe('My profile');
    expect(appProfileCopy('fr').email).toBeTruthy();
    expect(appProfileCopy('fr').firstPasswordTitle).toBe('Définir mon mot de passe');
    expect(appProfileCopy('de-DE').firstPasswordTitle).toBe('Set my password');
    expect(Object.keys(appProfileCopy('fr')).sort()).toEqual(Object.keys(appProfileCopy('en')).sort());
  });
});

import { readFileSync } from 'node:fs';

it('offers email and password changes alongside language, never another account target', () => {
  const source = readFileSync(new URL('../src/routes/profile/+page.svelte', import.meta.url), 'utf8');
  expect(source).toContain("'/api/users/profile/password'");
  expect(source).toContain("'/api/users/profile/email-change'");
  expect(source).toContain('current_password');
  expect(source).toContain('new_email');
  expect(source).toContain('new_password');
  expect(source).toContain('logoutApp()');
  expect(source).toContain("'/apiopen/auth/password-reset/request'");
  expect(source).toContain('profile?.has_local_password === false');
  expect(source).not.toContain('target_admin_id');
});

it('provides a public confirmation page in the correct session context', () => {
  const source = readFileSync(new URL('../src/routes/verify-email-change/+page.svelte', import.meta.url), 'utf8');
  expect(source).toContain("'/apiopen/auth/profile/email-change/complete'");
  expect(source).toContain('public: true');
  expect(source).toContain('history.replaceState');
});

it('uses the public language catalog and renders independent responsive panels only with a real language choice', () => {
  const source = readFileSync(new URL('../src/routes/profile/+page.svelte', import.meta.url), 'utf8');
  expect(source).toContain("'/apiopen/languages'");
  expect(source).not.toContain("'/apiopen/languages/account-options'");
  expect(source).toContain('{#if languages.length > 1}');
  expect(source).toContain('data-profile-details');
  expect(source).toContain('data-profile-password');
  expect(source).not.toContain('class="auth-shell"');
});


it('localizes avatar actions with English fallback', () => {
  expect(appProfileCopy('fr').avatarTitle).toBe('Photo de profil');
  expect(appProfileCopy('en').avatarTitle).toBe('Profile photo');
  expect(appProfileCopy('de').avatarRemove).toBe('Remove photo');
});
