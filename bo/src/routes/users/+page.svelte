<script lang="ts">
  import { getProjectBrand } from '../../../../branding';
  const brandName = getProjectBrand();
  import { onMount } from 'svelte';
  import { goto } from '$app/navigation';
  import { resolve } from '$app/paths';
  import Button from '../../../../components/Button.svelte';
  import Alert from '../../../../components/Alert.svelte';
  import Modal from '../../../../components/Modal.svelte';
  import Dropdown from '../../../../components/Dropdown.svelte';
  import { languageFlag } from '../../../../components/dropdown';
  import DataTable from '../../../../components/DataTable.svelte';
  import type { DataAction, DataColumn, SortOrder } from '../../../../components/data-table';
  import type { PageSize } from '../../../../components/pagination';
  import { ApiError } from '../../../../api/client';
  import { uiLanguage } from '../../../../api/locales';
  import { boApi, boApiBlob } from '../../../../api/session';
  import DocumentUploader from '../../../documents/DocumentUploader.svelte';
  import DocumentViewer from '../../../documents/DocumentViewer.svelte';
  import type { DocumentItem } from '../../../documents/types';
  import { boUsersCopy, isNeutralized, type BoUser, type BoUsersResponse } from '../../bo';

  let loading = $state(false);
  let busy = $state(false);
  let deleting = $state<number | null>(null);
  let resending = $state<number | null>(null);
  let editing = $state<BoUser | null>(null);
  let avatarOwner = $state<BoUser | null>(null);
  let avatar = $state<DocumentItem | null>(null);
  let avatarLoading = $state(false);
  let avatarBusy = $state(false);
  let avatarError = $state('');
  let avatarNotice = $state('');
  let avatarGeneration = 0;
  let avatarRead: AbortController | null = null;
  const avatarMaxBytes = 2 * 1024 * 1024;

  let showCreate = $state(false);
  let users = $state<BoUser[]>([]);
  let email = $state('');
  let editEmail = $state('');
  let accountLanguage = $state('');
  let editLanguage = $state('');
  let activeLanguages = $state<{ iso_code: string; name: string; primary: boolean }[]>([]);
  const languageOptions = $derived(activeLanguages.map((item) => ({
    value: item.iso_code, label: item.name, code: item.iso_code.toUpperCase(), icon: languageFlag(item.iso_code)
  })));

  let languagesError = $state('');
  let editEnabled = $state(true);
  let error = $state('');
  let message = $state('');
  let search = $state('');
  let sortKey = $state<string | null>('email');
  let sortOrder = $state<SortOrder>('asc');
  let page = $state(1);
  let limit = $state<PageSize>(20);

  const language = $derived($uiLanguage ?? (typeof navigator === 'undefined' ? 'en' : navigator.language));
  const t = $derived(boUsersCopy(language));
  const locale = $derived(language.toLowerCase().startsWith('fr') ? 'fr' : 'en');

  function selectedLanguage(code: string | null): string {
    return activeLanguages.length === 1
      ? (activeLanguages.find((item) => item.primary)?.iso_code ?? activeLanguages[0].iso_code)
      : (code && activeLanguages.some((item) => item.iso_code === code) ? code
        : (activeLanguages.find((item) => item.primary)?.iso_code ?? activeLanguages[0]?.iso_code ?? ''));
  }

  async function loadLanguages(): Promise<void> {
    languagesError = '';
    try {
      const response = await boApi<{ data: { iso_code: string; name: string; primary: boolean }[] }>('/apibo/languages/account-options');
      activeLanguages = Array.isArray(response.data) ? response.data : [];
      accountLanguage = selectedLanguage(accountLanguage);
      editLanguage = selectedLanguage(editLanguage);
      if (activeLanguages.length === 0) languagesError = t.failure;
    } catch (cause) {
      languagesError = explain(cause);
      activeLanguages = [];
    }
  }

  const columns = $derived<DataColumn<BoUser>[]>([
    { key: 'email', label: t.email, sortable: true },
    { key: 'email_verified', label: t.emailState,
      format: (v) => v ? t.verified : t.unverified },
    { key: 'enabled', label: t.state,
      format: (v, row) => isNeutralized(row) ? t.anonymized : v ? t.enabled : t.disabled },
    { key: 'created_at', label: t.createdAt, sortable: true,
      format: (v) => new Date(String(v)).toLocaleDateString(language) }
  ]);
  const actions = $derived<DataAction<BoUser>[]>([
    {
      key: 'edit', label: t.edit, disabled: isNeutralized, onClick: (row) => edit(row)
    },
    {
      key: 'avatar', label: t.avatarTitle, disabled: isNeutralized, onClick: (row) => openAvatar(row)
    },
    {
      key: 'resend', label: (row) => row.email_verified ? t.verified : row.invitation_pending ? t.resend : t.resendVerification,
      disabled: (row) => isNeutralized(row) || row.email_verified || !row.enabled || resending !== null,
      onClick: (row) => { void resend(row.id); }
    },
    {
      key: 'delete', variant: 'danger', label: t.delete,
      disabled: (row) => isNeutralized(row) || deleting !== null,
      onClick: (row) => { void remove(row.id); }
    }
  ]);
  const filtered = $derived(
    [...users]
      .filter((user) => user.email.toLocaleLowerCase().includes(search.toLocaleLowerCase()))
      .sort((a, b) => {
        const key = sortKey === 'created_at' ? 'created_at' : 'email';
        return a[key].localeCompare(b[key], language, { sensitivity: 'base' }) *
          (sortOrder === 'asc' ? 1 : -1);
      })
  );
  const visible = $derived(filtered.slice((page - 1) * limit, page * limit));

  function explain(cause: unknown): string {
    if (cause instanceof ApiError) {
      if (cause.status === 401) {
        void goto(resolve('/login'), { replaceState: true });
        return t.session;
      }
      if (cause.status === 403) return t.forbidden;
      if (cause.status === 409) return t.conflict;
      if (cause.status === 400) return t.invalid;
    }
    return t.failure;
  }

  async function refresh(): Promise<void> {
    loading = true;
    error = '';
    try {
      const result = await boApi<BoUsersResponse>('/apibo/users');
      users = Array.isArray(result.data) ? result.data : [];
    } catch (cause) {
      error = explain(cause);
    } finally {
      loading = false;
    }
  }

  onMount(() => { void refresh(); void loadLanguages(); });

  function avatarPath(owner: BoUser): string {
    return '/apibo/users/' + owner.id + '/avatar';
  }

  function avatarFailure(cause: unknown): string {
    if (cause instanceof ApiError) {
      if (cause.status === 401 || cause.status === 403) return explain(cause);
      if (cause.status === 409) return t.avatarConflict;
      if (cause.status === 413) return t.avatarTooLarge;
      if (cause.status === 400) return t.avatarInvalid;
    }
    return t.avatarFailure;
  }

  function closeAvatar(): void {
    avatarGeneration++;
    avatarRead?.abort();
    avatarRead = null;
    avatarOwner = null;
    avatar = null;
    avatarBusy = false;
    avatarLoading = false;
    avatarError = '';
    avatarNotice = '';
  }

  function openAvatar(owner: BoUser): void {
    if (isNeutralized(owner)) return;
    closeAvatar();
    avatarOwner = owner;
    void loadAvatar();
  }

  async function loadAvatar(): Promise<void> {
    const owner = avatarOwner;
    if (!owner || avatarBusy) return;
    avatarRead?.abort();
    const controller = new AbortController();
    avatarRead = controller;
    const generation = avatarGeneration;
    avatarLoading = true;
    avatarError = '';
    try {
      const result = await boApi<{ data: DocumentItem | null }>(avatarPath(owner), {
        skipLocales: true, signal: controller.signal
      });
      if (generation === avatarGeneration && !controller.signal.aborted) avatar = result.data;
    } catch (cause) {
      if (generation === avatarGeneration && !controller.signal.aborted) avatarError = avatarFailure(cause);
    } finally {
      if (generation === avatarGeneration && !controller.signal.aborted) avatarLoading = false;
    }
  }

  async function uploadAvatar(file: File): Promise<void> {
    const owner = avatarOwner;
    if (!owner || !owner.enabled || avatarBusy || avatarLoading) throw new Error('avatar_busy');
    const generation = avatarGeneration;
    avatarBusy = true;
    avatarError = '';
    avatarNotice = '';
    try {
      const body = new FormData();
      body.append('file', file);
      const result = await boApi<{ data: DocumentItem }>(avatarPath(owner), {
        method: 'POST', body, skipLocales: true, headers: { 'Accept-Language': locale }
      });
      if (generation === avatarGeneration) avatar = result.data;
    } catch (cause) {
      if (generation === avatarGeneration) avatarError = avatarFailure(cause);
      throw cause;
    } finally {
      if (generation === avatarGeneration) avatarBusy = false;
    }
  }

  async function removeAvatar(): Promise<void> {
    const owner = avatarOwner;
    if (!owner || !avatar || avatarBusy || avatarLoading || !window.confirm(t.avatarConfirmRemove)) return;
    const generation = avatarGeneration;
    avatarBusy = true;
    avatarError = '';
    avatarNotice = '';
    try {
      await boApi<{ data: null }>(avatarPath(owner), { method: 'DELETE', skipLocales: true });
      if (generation === avatarGeneration) {
        avatar = null;
        avatarNotice = t.avatarRemoved;
      }
    } catch (cause) {
      if (generation === avatarGeneration) avatarError = avatarFailure(cause);
    } finally {
      if (generation === avatarGeneration) avatarBusy = false;
    }
  }

  async function loadAvatarPreview(item: DocumentItem, signal: AbortSignal): Promise<Blob> {
    const owner = avatarOwner;
    if (!owner) throw new Error('avatar_owner_unavailable');
    const generation = avatarGeneration;
    try {
      return await boApiBlob(avatarPath(owner) + '/preview', { maxBytes: avatarMaxBytes, mimeType: item.mimeType }, { signal, skipLocales: true, uiLang: language });
    } catch (cause) {
      if (generation === avatarGeneration && !signal.aborted && cause instanceof ApiError && cause.status === 401) explain(cause);
      throw cause;
    }
  }

  function openCreate(): void {
    email = '';
    accountLanguage = selectedLanguage(null);
    error = '';
    showCreate = true;
  }

  async function create(event: SubmitEvent): Promise<void> {
    event.preventDefault();
    if (busy) return;
    error = '';
    message = '';
    busy = true;
    try {
      const result = await boApi<{ id: number; invitation_sent: boolean }>('/apibo/users', {
        method: 'POST', body: JSON.stringify({ email: email.trim(), language: selectedLanguage(accountLanguage), locale })
      });
      showCreate = false;
      message = result.invitation_sent ? t.created : t.created + ' ' + t.mailPending;
      await refresh();
    } catch (cause) {
      error = explain(cause);
    } finally {
      busy = false;
    }
  }

  function edit(user: BoUser): void {
    if (isNeutralized(user)) return;
    editing = user;
    editEmail = user.email;
    editLanguage = selectedLanguage(user.language);
    editEnabled = user.enabled;
    message = '';
    error = '';
  }

  async function save(): Promise<void> {
    if (busy || !editing) return;
    busy = true;
    error = '';
    message = '';
    try {
      const result = await boApi<{ confirmation_sent: boolean | null }>('/apibo/users/' + editing.id, {
        method: 'PATCH',
        body: JSON.stringify({ email: editEmail.trim(), enabled: editEnabled, language: selectedLanguage(editLanguage), locale })
      });
      editing = null;
      message = result.confirmation_sent === false ? t.updated + ' ' + t.mailPending : t.updated;
      await refresh();
    } catch (cause) {
      error = explain(cause);
    } finally {
      busy = false;
    }
  }

  async function resend(id: number): Promise<void> {
    if (resending !== null) return;
    resending = id;
    error = '';
    message = '';
    try {
      const result = await boApi<{ status: string; invitation_sent: boolean; confirmation_sent?: boolean }>(
        `/apibo/users/${id}/invitations/resend`, {
          method: 'POST', body: JSON.stringify({ locale })
        }
      );
      message = result.status === 'verification_resent' && result.confirmation_sent ? t.verificationResent
        : result.invitation_sent ? t.resent : t.mailPending;
    } catch (cause) {
      error = explain(cause);
    } finally {
      resending = null;
    }
  }

  async function remove(id: number): Promise<void> {
    if (deleting !== null || !window.confirm(t.confirmDelete)) return;
    deleting = id;
    error = '';
    message = '';
    try {
      await boApi<{ status: string }>('/apibo/users/' + id, { method: 'DELETE' });
      message = t.deleted;
      await refresh();
    } catch (cause) {
      error = explain(cause);
    } finally {
      deleting = null;
    }
  }
</script>

<svelte:head><title>{t.title} | {$brandName} BO</title></svelte:head>
<div class="users">
  <header class="page-heading">
    <div><h1>{t.heading}</h1><p>{t.intro}</p></div>
    <Button type="button" onclick={openCreate}>{t.create}</Button>
  </header>
  {#if message}<Alert kind="success">{message}</Alert>{/if}
  {#if error && !showCreate && !editing}<Alert kind="error">{error}</Alert>{/if}
  <section class="panel">
    <div class="section-heading">
      <h2>{t.list}</h2>
      <Button type="button" variant="secondary" onclick={refresh} disabled={loading}>{t.refresh}</Button>
    </div>
    <DataTable rows={visible} {columns} {actions}
      {loading} emptyMessage={t.none}
      filters={[{ key: 'search', label: t.search, type: 'search', placeholder: t.searchHint }]}
      filterValues={{ search }}
      onFilterChange={(_, value) => { search = value; page = 1; }}
      {sortKey} {sortOrder}
      onSortChange={(key, order) => { sortKey = key; sortOrder = order; page = 1; }}
      pagination={{
        page, limit, total: filtered.length,
        onPageChange: (value) => page = value,
        onLimitChange: (value) => { limit = value; page = 1; }
      }} />
  </section>

  <Modal open={showCreate} title={t.create} onClose={() => showCreate = false}>
    <p>{t.inviteIntro}</p>
    {#if error}<Alert kind="error">{error}</Alert>{/if}
    <form class="modal-form" onsubmit={create}>
      <label for="user-email">{t.email}</label>
      <input id="user-email" type="email" bind:value={email} maxlength="254" autocomplete="email" required />
      {#if activeLanguages.length > 1}
        <span class="field-label">{t.accountLanguage}</span>
        <Dropdown value={accountLanguage} options={languageOptions}
          label={t.accountLanguage} onChange={(value) => { accountLanguage = value; }}
          disabled={busy} />
      {/if}
      {#if languagesError}<Alert kind="error">{languagesError}</Alert>{/if}
      <div class="modal-actions">
        <Button type="button" variant="secondary" onclick={() => showCreate = false}>{t.cancel}</Button>
        <Button type="submit" variant="success" disabled={busy || activeLanguages.length === 0 || (activeLanguages.length > 1 && !accountLanguage)}>{busy ? t.creating : t.create}</Button>
      </div>
    </form>
  </Modal>

  <Modal open={avatarOwner !== null} title={t.avatarTitle} onClose={closeAvatar}>
    {#if avatarOwner}
      {#key avatarOwner.id}
        <section class="avatar-panel" data-bo-avatar aria-label={t.avatarTitle}>
          <p>{avatarOwner.email}</p>
          <p>{t.avatarHelp}</p>
          {#if avatarLoading}
            <p role="status">{t.loading}</p>
          {:else}
            {#if avatar}
              <div class="avatar-preview">
                {#key avatar.id}
                  <DocumentViewer document={avatar} language={language} maxPreviewBytes={avatarMaxBytes} loadPrivatePreview={loadAvatarPreview} />
                {/key}
              </div>
              <Button type="button" variant="danger" disabled={avatarBusy} onclick={removeAvatar}>{t.avatarRemove}</Button>
            {:else}
              <p>{t.avatarEmpty}</p>
            {/if}
            {#if avatarOwner.enabled}
              <DocumentUploader language={language} maxBytes={avatarMaxBytes} accept="image/jpeg,image/png,image/webp" disabled={avatarBusy} onUpload={uploadAvatar} />
            {:else}
              <p>{t.avatarDisabled}</p>
            {/if}
            {#if avatarError}
              <Alert kind="error">{avatarError}</Alert>
              <Button type="button" variant="secondary" disabled={avatarBusy} onclick={loadAvatar}>{t.refresh}</Button>
            {/if}
            {#if avatarNotice}<Alert kind="success">{avatarNotice}</Alert>{/if}
          {/if}
        </section>
      {/key}
    {/if}
  </Modal>

  <Modal open={editing !== null} title={t.edit} onClose={() => editing = null}>
    {#if editing}
      {#if error}<Alert kind="error">{error}</Alert>{/if}
      <form class="modal-form" onsubmit={(event) => { event.preventDefault(); void save(); }}>
        <label for="edit-user-email">{t.email}</label>
        <input id="edit-user-email" type="email" bind:value={editEmail} maxlength="254" required />
        {#if activeLanguages.length > 1}
        <span class="field-label">{t.accountLanguage}</span>
        <Dropdown value={editLanguage} options={languageOptions}
          label={t.accountLanguage} onChange={(value) => { editLanguage = value; }}
          disabled={busy} />
      {/if}
      {#if languagesError}<Alert kind="error">{languagesError}</Alert>{/if}
      <span class="field-label">{t.state}</span>
        <Dropdown value={editEnabled ? '1' : '0'}
          options={[{ value: '1', label: t.enabled }, { value: '0', label: t.disabled }]}
          label={t.state} onChange={(value) => { editEnabled = value === '1'; }}
          disabled={busy} />
        <div class="modal-actions">
          <Button type="button" variant="secondary" onclick={() => editing = null}>{t.cancel}</Button>
          <Button type="submit" variant="success" disabled={busy || activeLanguages.length === 0 || (activeLanguages.length > 1 && !editLanguage)}>{busy ? t.saving : t.save}</Button>
        </div>
      </form>
    {/if}
  </Modal>
</div>

<style>
  .avatar-panel { display: grid; gap: 12px; }
  .avatar-panel p { margin: 0; overflow-wrap: anywhere; }
  .avatar-preview { max-width: 180px; overflow-wrap: anywhere; }
  .avatar-preview :global(img) { width: 144px; height: 144px; object-fit: cover; border-radius: 50%; }
  .users { max-width: 1200px; margin: auto; display: grid; gap: 20px; }
  .page-heading, .section-heading { display: flex; align-items: center; justify-content: space-between; gap: 18px; flex-wrap: wrap; }
  .page-heading h1, .section-heading h2 { margin: 0; }
  .page-heading p, .modal-form p { color: var(--bo-muted); }
  .panel { background: var(--bo-surface); color: var(--bo-text); border: 1px solid var(--bo-border); border-radius: 14px; padding: 24px; min-width: 0; }
  .section-heading { margin-bottom: 18px; }
  .modal-form { display: grid; gap: 10px; margin-top: 16px; }
  .modal-form label, .field-label { font-weight: 650; }
  .field-label { display: block; }
  .modal-form input { width: 100%; min-width: 0; border: 1px solid var(--bo-border); border-radius: 8px; padding: 11px; font: inherit; background: var(--bo-input); color: var(--bo-text); }
  .modal-form input:focus-visible { outline: 2px solid var(--bo-focus); outline-offset: 2px; }
  .modal-actions { display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap; margin-top: 14px; }
</style>
