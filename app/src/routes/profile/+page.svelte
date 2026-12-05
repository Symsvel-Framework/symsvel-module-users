<script lang="ts">
  import { getProjectBrand } from '../../../../branding';
  const brandName = getProjectBrand();
  import { onMount } from 'svelte';
  import { beforeNavigate, goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import { page } from '$app/state';
  import type { Component } from 'svelte';
  import type { Path } from '$app/types';
  import { api, ApiError } from '../../../../api/client';
  import { appApi, logoutApp } from '../../../../api/session';
  import { appApiBlob } from '../../../../api/session';
  import DocumentUploader from '../../../documents/DocumentUploader.svelte';
  import DocumentViewer from '../../../documents/DocumentViewer.svelte';
  import type { DocumentItem } from '../../../documents/types';
  import { invalidateAccountAvatar } from '../../avatar';
  import { uiLanguage } from '../../../../api/locales';
  import { passwordStrength } from '../../../../password/strength';
  import PasswordFeedback from '../../../../password/PasswordFeedback.svelte';
  import {
    appProfileCopy, type AppSelfProfile, type AppSelfProfileResponse, type ProfileLanguage
  } from '../../profile';

  import { availableProfileTabs, type ProfileTabExtension, type ProfileTabInstance } from '../../profile-tabs';

  let profile = $state<AppSelfProfile | null>(null);
  let languages = $state<ProfileLanguage[]>([]);
  let selected = $state('');
  let newEmail = $state('');
  let emailPassword = $state('');
  let emailBusy = $state(false);
  let emailError = $state('');
  let emailNotice = $state('');
  let currentPassword = $state('');
  let newPassword = $state('');
  let confirmPassword = $state('');
  let passwordBusy = $state(false);
  let passwordError = $state('');
  let passwordNotice = $state('');
  let resetBusy = $state(false);
  let resetAccepted = $state(false);
  let resetError = $state('');
  const needsFirstPassword = $derived(profile?.has_local_password === false);
  const passwordPolicy = $derived(passwordStrength(newPassword));
  let avatar = $state<DocumentItem | null>(null);
  let avatarLoading = $state(true);
  let avatarBusy = $state(false);
  let avatarError = $state('');
  let avatarNotice = $state('');
  const avatarPath = '/api/users/profile/avatar';
  const avatarMaxBytes = 2 * 1024 * 1024;
  let loading = $state(true);
  let saving = $state(false);
  let error = $state('');
  let notice = $state('');
  const locale = $derived($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language));
  const t = $derived(appProfileCopy(locale));
  // GDPR owns the preferences and its single runtime. No hard dependency on the optional outlet.
  const ConsentOutlet = import.meta.glob<Component<{ profile?: boolean; scope?: 'app' | 'front'; language?: string }> | undefined>('../../../gdpr/ConsentOutlet.svelte', { eager: true, import: 'default' })['../../../gdpr/ConsentOutlet.svelte'];
  // Optional security providers are discovered only after module assembly.
  const securityOutlets = Object.entries(import.meta.glob<Component<{ language: string }>>(
    '../../../*/ProfileSecurity.svelte', { eager: true, import: 'default' }
  ));
  // Optional tabs are owned and authorized by their respective modules.
  const tabExtensions = Object.values(import.meta.glob<ProfileTabExtension>(
    '../../../*/ProfileTab.ts', { eager: true, import: 'default' }
  ));
  let availableTabs = $state<ProfileTabExtension[]>([]);
  let extensionInstance = $state<ProfileTabInstance>();
  const requestedTab = $derived(page.url.searchParams.get('tab'));
  const activeExtension = $derived(availableTabs.find(item => item.id === requestedTab));
  const Extension = $derived(activeExtension?.component);
  const tab = $derived(requestedTab === 'security' ? 'security'
    : requestedTab === 'consents' && ConsentOutlet ? 'consents'
    : activeExtension?.id ?? 'details');

  beforeNavigate(navigation => {
    // External/document unload is handled by the mounted extension itself.
    if (!activeExtension || navigation.willUnload || !extensionInstance) return;
    if (navigation.to?.url.pathname === page.url.pathname
      && navigation.to.url.searchParams.get('tab') === activeExtension.id) return;
    if (!extensionInstance.canLeave()) navigation.cancel();
  });
  const profilePath = resolve('/profile' as Path);

  function explain(cause: unknown): string {
    if (cause instanceof ApiError && cause.status === 401) {
      void goto(resolve('/login'), { replaceState: true });
      return t.session;
    }
    return t.failure;
  }
  async function load(): Promise<void> {
    loading = true;
    error = '';
    try {
      const account = await appApi<AppSelfProfileResponse>('/api/users/profile');
      profile = account.data;
      void loadAvatar();
      availableTabs = await availableProfileTabs(tabExtensions);
      try {
        const choices = await api<{ data: ProfileLanguage[] }>('/apiopen/languages', { public: true });
        languages = Array.isArray(choices.data) ? choices.data : [];
      } catch {
        // The personal account remains accessible if the language catalog is unavailable.
        languages = [];
      }
      selected = profile.language ?? languages.find((item) => item.primary)?.iso_code ?? '';
    } catch (cause) {
      error = explain(cause);
    } finally {
      loading = false;
    }
  }
  onMount(() => { void load(); });

  function avatarFailure(cause: unknown): string {
    if (cause instanceof ApiError) {
      if (cause.status === 401) return explain(cause);
      if (cause.status === 409) return t.avatarConflict;
      if (cause.status === 413) return t.avatarTooLarge;
      if (cause.status === 400) return t.avatarInvalid;
    }
    return t.avatarFailure;
  }

  async function loadAvatar(refreshTopbar = false): Promise<void> {
    avatarLoading = true;
    avatarError = '';
    try {
      const result = await appApi<{ data: DocumentItem | null }>(avatarPath, { skipLocales: true });
      avatar = result.data;
      if (refreshTopbar) invalidateAccountAvatar();
    } catch (cause) {
      avatarError = avatarFailure(cause);
    } finally {
      avatarLoading = false;
    }
  }

  async function uploadAvatar(file: File): Promise<void> {
    if (avatarBusy || avatarLoading || !profile) throw new Error('avatar_busy');
    avatarBusy = true;
    avatarError = '';
    avatarNotice = '';
    try {
      const body = new FormData();
      body.append('file', file);
      const result = await appApi<{ data: DocumentItem }>(avatarPath, {
        method: 'POST', body, skipLocales: true,
        headers: { 'Accept-Language': locale.toLowerCase().startsWith('fr') ? 'fr' : 'en' }
      });
      avatar = result.data;
      invalidateAccountAvatar();
    } catch (cause) {
      avatarError = avatarFailure(cause);
      throw cause;
    } finally {
      avatarBusy = false;
    }
  }

  async function removeAvatar(): Promise<void> {
    if (avatarBusy || avatarLoading || !avatar) return;
    avatarBusy = true;
    avatarError = '';
    avatarNotice = '';
    try {
      await appApi<{ data: null }>(avatarPath, { method: 'DELETE', skipLocales: true });
      avatar = null;
      invalidateAccountAvatar();
      avatarNotice = t.avatarRemoved;
    } catch (cause) {
      avatarError = avatarFailure(cause);
    } finally {
      avatarBusy = false;
    }
  }

  async function loadAvatarPreview(item: DocumentItem, signal: AbortSignal): Promise<Blob> {
    try {
      return await appApiBlob(avatarPath + '/preview', { maxBytes: avatarMaxBytes, mimeType: item.mimeType }, { signal, skipLocales: true, uiLang: locale });
    } catch (cause) {
      if (!signal.aborted && cause instanceof ApiError && cause.status === 401) explain(cause);
      throw cause;
    }
  }

  async function save(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (saving || !profile || languages.length < 2 || !languages.some((item) => item.iso_code === selected)) return;
    saving = true;
    error = '';
    notice = '';
    try {
      const updated = await appApi<AppSelfProfileResponse>('/api/users/profile', {
        method: 'PATCH', body: JSON.stringify({ language: selected })
      });
      profile = updated.data;
      notice = t.saved;
    } catch (cause) {
      error = explain(cause);
    } finally {
      saving = false;
    }
  }


  async function changeEmail(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (emailBusy || !profile || needsFirstPassword) return;
    emailError = '';
    emailNotice = '';
    if (!newEmail.includes('@') || newEmail.trim().toLowerCase() === profile.email.toLowerCase()) {
      emailError = t.emailChangeInvalid;
      return;
    }
    emailBusy = true;
    try {
      await appApi<{ status: string }>('/api/users/profile/email-change', {
        method: 'POST',
        body: JSON.stringify({
          new_email: newEmail.trim(),
          current_password: emailPassword,
          locale: locale.toLowerCase().startsWith('fr') ? 'fr' : 'en'
        })
      });
      newEmail = '';
      emailPassword = '';
      emailNotice = t.emailSent;
    } catch (cause) {
      emailError = cause instanceof ApiError && cause.status === 403
        ? t.emailChangeInvalid : t.emailChangeUnavailable;
    } finally {
      emailBusy = false;
    }
  }

  // Reuse the native Auth recovery endpoint, without signing out or sending credentials.
  async function requestPasswordLink(): Promise<void> {
    if (resetBusy || resetAccepted || !profile?.email_verified) return;
    resetBusy = true;
    resetError = '';
    try {
      await api<{ status: 'accepted' }>('/apiopen/auth/password-reset/request', {
        public: true, method: 'POST',
        body: JSON.stringify({ email: profile.email, locale: locale.toLowerCase().startsWith('fr') ? 'fr' : 'en' })
      });
      resetAccepted = true;
    } catch {
      resetError = t.passwordLinkFailed;
    } finally {
      resetBusy = false;
    }
  }

  async function changePassword(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (passwordBusy || needsFirstPassword) return;
    passwordError = '';
    passwordNotice = '';
    if (newPassword !== confirmPassword) {
      passwordError = t.passwordMismatch;
      return;
    }
    if (!passwordPolicy.valid || newPassword === currentPassword) {
      passwordError = newPassword === currentPassword ? t.passwordInvalid : t.passwordLength;
      return;
    }
    passwordBusy = true;
    try {
      await appApi<{ status: string }>('/api/users/profile/password', {
        method: 'POST',
        body: JSON.stringify({ current_password: currentPassword, new_password: newPassword })
      });
      currentPassword = '';
      newPassword = '';
      confirmPassword = '';
      passwordNotice = t.passwordSuccess;
      await logoutApp();
      await goto(resolve('/login'), { replaceState: true });
    } catch (cause) {
      passwordError = cause instanceof ApiError && cause.status === 403 ? t.passwordInvalid : explain(cause);
    } finally {
      passwordBusy = false;
    }
  }

</script>

<svelte:head><title>{t.title} | {$brandName} App</title></svelte:head>
<section class="profile-page">
    <header><h1>{t.title}</h1></header>
    <p>{t.intro}</p>
    {#if error}<p class="alert" role="alert">{error}</p>{/if}
    {#if notice}<p class="success" role="status">{notice}</p>{/if}
    {#if loading}<p role="status">{t.loading}</p>{/if}
    {#if profile}
    <nav class="profile-tabs" aria-label={t.title}>
      <a href={profilePath} aria-current={tab === 'details' ? 'page' : undefined}>{t.detailsTab}</a>
      <a href={resolve('/profile?tab=security' as Path)} aria-current={tab === 'security' ? 'page' : undefined}>{t.securityTab}</a>
      {#if ConsentOutlet}<a href={resolve('/profile?tab=consents' as Path)} aria-current={tab === 'consents' ? 'page' : undefined}>{t.consentsTab}</a>{/if}
      {#each availableTabs as extension (extension.id)}
        <a href={resolve(('/profile?tab=' + encodeURIComponent(extension.id)) as Path)} aria-current={tab === extension.id ? 'page' : undefined}>{extension.title(locale)}</a>
      {/each}
    </nav>
    <div class="profile-grid">
      {#if tab === 'details'}
      <section class="profile-card" data-profile-details>
      <section class="avatar-panel" data-profile-avatar aria-label={t.avatarTitle}>
        <h2>{t.avatarTitle}</h2>
        <p>{t.avatarHelp}</p>
        {#if avatarLoading}
          <p role="status">{t.avatarLoading}</p>
        {:else}
          {#if avatar}
            <div class="avatar-preview">
              {#key avatar.id}
                <DocumentViewer document={avatar} language={locale} maxPreviewBytes={avatarMaxBytes} loadPrivatePreview={loadAvatarPreview} />
              {/key}
            </div>
            <div class="form avatar-actions">
              <button class="avatar-remove" type="button" disabled={avatarBusy} onclick={removeAvatar}>{t.avatarRemove}</button>
            </div>
          {:else}
            <p class="avatar-placeholder">{t.avatarEmpty}</p>
          {/if}
          <DocumentUploader language={locale} maxBytes={avatarMaxBytes} accept="image/jpeg,image/png,image/webp" disabled={avatarBusy} onUpload={uploadAvatar} />
          {#if avatarError}
            <p class="alert" role="alert">{avatarError}</p>
            <div class="form avatar-actions">
              <button type="button" disabled={avatarBusy} onclick={() => loadAvatar(true)}>{t.avatarReload}</button>
            </div>
          {/if}
          {#if avatarNotice}<p class="success" role="status">{avatarNotice}</p>{/if}
        {/if}
      </section>
      <div class="profile-divider"></div>
      <dl>
        <div><dt>{t.email}</dt><dd>{profile.email}</dd></div>
        <div><dt>{t.verification}</dt><dd>{profile.email_verified ? t.verified : t.unverified}</dd></div>
      </dl>
      {#if languages.length > 1}
      <form class="form" data-profile-language onsubmit={save}>
        <label for="profile-language">{t.language}</label>
        <select id="profile-language" bind:value={selected} disabled={languages.length < 2 || saving} required>
          {#each languages as item (item.iso_code)}
            <option value={item.iso_code}>{item.name} ({item.iso_code})</option>
          {/each}
        </select>
          <button type="submit" disabled={saving || !selected || selected === profile.language}>
            {saving ? t.busy : t.save}
          </button>
      </form>
      {/if}

      <div class="profile-divider"></div>
      {#if needsFirstPassword}
        <h2>{t.emailChangeTitle}</h2>
        <p>{t.passwordRequiredForEmail}</p>
        <p><a href={resolve('/profile?tab=security' as Path)}>{t.securityTab}</a></p>
      {:else}
      <form class="form" onsubmit={changeEmail}>
        <h2>{t.emailChangeTitle}</h2>
        {#if emailError}<p class="alert" role="alert">{emailError}</p>{/if}
        {#if emailNotice}<p class="success" role="status">{emailNotice}</p>{/if}
        <label for="user-email-new">{t.newEmail}</label>
        <input id="user-email-new" type="email" autocomplete="email" bind:value={newEmail}
          required maxlength="254" disabled={emailBusy} />
        <label for="user-email-password">{t.emailCurrentPassword}</label>
        <input id="user-email-password" type="password" autocomplete="current-password"
          bind:value={emailPassword} required disabled={emailBusy} />
        <p>{t.emailChangeHelp}</p>
        <button type="submit" disabled={emailBusy || !newEmail || !emailPassword}>
          {t.sendEmailConfirmation}
        </button>
      </form>
      {/if}
      </section>
      {:else if tab === 'security'}
      <section class="profile-card" data-profile-password>
      {#if needsFirstPassword}
        <h2>{t.firstPasswordTitle}</h2>
        <p>{t.firstPasswordHelp}</p>
      {:else}
      <form class="form" onsubmit={changePassword}>
        <h2>{t.passwordTitle}</h2>
        {#if passwordError}<p class="alert" role="alert">{passwordError}</p>{/if}
        {#if passwordNotice}<p class="success" role="status">{passwordNotice}</p>{/if}
        <label for="user-password-current">{t.currentPassword}</label>
        <input id="user-password-current" type="password" autocomplete="current-password" required
          bind:value={currentPassword} disabled={passwordBusy} />
        <label for="user-password-next">{t.newPassword}</label>
        <input id="user-password-next" type="password" autocomplete="new-password" maxlength="1024"
          bind:value={newPassword} required disabled={passwordBusy} />
        <PasswordFeedback password={newPassword} />
        <label for="user-password-confirm">{t.confirmPassword}</label>
        <input id="user-password-confirm" type="password" autocomplete="new-password" maxlength="1024"
          bind:value={confirmPassword} required disabled={passwordBusy} />
        <button type="submit" disabled={passwordBusy || !currentPassword || !passwordPolicy.valid || newPassword === currentPassword || newPassword !== confirmPassword}>
          {t.passwordSave}
        </button>
      </form>
      {/if}
      {#if profile.email_verified}
        {#if !needsFirstPassword}<div class="profile-divider"></div>{/if}
        {#if resetError}<p class="alert" role="alert">{resetError}</p>{/if}
        {#if resetAccepted}
          <p class="success" role="status">{t.passwordLinkAccepted}</p>
        {:else}
          <div class="form">
            <button type="button" disabled={resetBusy} onclick={requestPasswordLink}>
              {resetBusy ? t.busy : needsFirstPassword ? t.sendPasswordLink : t.forgotPasswordLink}
            </button>
          </div>
        {/if}
      {/if}
      </section>
      {#each securityOutlets as [path, SecurityOutlet] (path)}
        <section class="profile-card" data-profile-security-provider>
          <SecurityOutlet language={locale} />
        </section>
      {/each}
      {:else if activeExtension && Extension}
      {#key activeExtension.id}
        <section class="profile-card" data-profile-extension={activeExtension.id}>
          <Extension bind:this={extensionInstance} language={locale} />
        </section>
      {/key}
      {:else if ConsentOutlet}
      <section class="profile-card" data-profile-consents>
        <ConsentOutlet profile scope="app" language={locale} />
        <p class="profile-privacy-link"><a href={resolve('/privacy' as Path)}>{t.privacyPolicy}</a></p>
      </section>
      {/if}
    </div>
    {/if}
</section>

<style>
  .avatar-panel { display: grid; gap: 12px; }
  .avatar-panel p { margin: 0; }
  .avatar-actions { margin-top: 0; }
  .avatar-actions button { justify-self: start; margin-top: 0; }
  .avatar-actions .avatar-remove { background: #fff; color: #9d2626; border: 1px solid #e8b8b8; }
  .avatar-actions .avatar-remove:hover:not(:disabled) { background: #fff1f1; }
  .avatar-actions button:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
  .avatar-preview { max-width: 180px; overflow-wrap: anywhere; }
  .avatar-preview :global(img) { width: 144px; height: 144px; object-fit: cover; border-radius: 50%; }
  .avatar-placeholder { color: #667085; }
  .profile-page { max-width: 1160px; margin: 0 auto; }
  .profile-page h1 { margin: 0; }
  .profile-tabs { display: flex; flex-wrap: wrap; gap: 8px 20px; margin: 20px 0; border-bottom: 1px solid #e2e7ee; }
  .profile-tabs a { color: inherit; padding: 10px 4px; text-decoration: none; border-bottom: 2px solid transparent; }
  .profile-tabs a[aria-current='page'] { border-color: currentColor; font-weight: 650; }
  .profile-tabs a:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
  .profile-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 320px), 1fr)); align-items: start; gap: 20px; }
  .profile-card { min-width: 0; background: #fff; border: 1px solid #e2e7ee; border-radius: 14px; padding: 24px; }
  .profile-card h2 { font-size: 1.05rem; margin: 0 0 4px; }
  .profile-card[data-profile-password] .form { margin-top: 0; }
  dl { display: grid; gap: 12px; margin: 22px 0; }
  dl div { display: grid; gap: 3px; }
  dt { font-weight: 650; color: #667085; }
  dd { margin: 0; overflow-wrap: anywhere; }
  .form select { width: 100%; padding: 12px; border: 1px solid #ccd4df; border-radius: 9px; font: inherit; }
  .profile-privacy-link { margin-top: 24px; padding-top: 16px; border-top: 1px solid #e2e7ee; font-size: .875rem; }
  .profile-divider { border-top: 1px solid #d7dce5; margin: 20px 0; }
  .form input { width: 100%; box-sizing: border-box; }
  .success { padding: 11px 13px; background: #edf9f2; color: #166243; border-radius: 9px; }
</style>
