<script lang="ts">
  import { appApi, appApiBlob } from '../../api/session';
  import type { DocumentItem } from '../documents/types';
  import { avatarRevision } from './avatar';

  let { language, userId }: { language: string; userId: number } = $props();
  let src = $state<string | null>(null);
  const maxBytes = 2 * 1024 * 1024;
  const path = '/api/users/profile/avatar';
  const allowed = new Set(['image/jpeg', 'image/png', 'image/webp']);

  $effect(() => {
    const owner = userId;
    const locale = language;
    // The revision is intentionally only an invalidation, not a document cache.
    const version = $avatarRevision;
    const controller = new AbortController();
    let objectUrl: string | null = null;
    src = null;

    if (Number.isSafeInteger(owner) && owner > 0 && version >= 0) {
      void (async () => {
        try {
          const result = await appApi<{ data: DocumentItem | null }>(path, {
            signal: controller.signal, skipLocales: true
          });
          const item = result.data;
          if (controller.signal.aborted || !item || item.visibility !== 'private'
            || !allowed.has(item.mimeType) || !Number.isSafeInteger(item.size)
            || item.size < 1 || item.size > maxBytes) return;

          const blob = await appApiBlob(path + '/preview', { maxBytes, mimeType: item.mimeType }, {
            signal: controller.signal, skipLocales: true, uiLang: locale
          });
          if (controller.signal.aborted || blob.size !== item.size || blob.type !== item.mimeType) return;

          objectUrl = URL.createObjectURL(blob);
          src = objectUrl;
        } catch {
          // A photo failure must not make the authenticated navigation unusable.
          // Native session transport still owns authorization and invalidation.
        }
      })();
    }

    return () => {
      controller.abort();
      if (objectUrl) URL.revokeObjectURL(objectUrl);
    };
  });
</script>

<span class="account-avatar" data-account-avatar aria-hidden="true">
  {#if src}
    <img {src} alt="" referrerpolicy="no-referrer" onerror={() => { src = null; }} />
  {:else}
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round">
      <circle cx="12" cy="8" r="3.5" />
      <path d="M5 20v-1a7 7 0 0 1 14 0v1" />
    </svg>
  {/if}
</span>

<style>
  .account-avatar { display: inline-grid; place-items: center; flex: none; width: 32px; height: 32px; border-radius: 50%; overflow: hidden; border: 1px solid currentColor; }
  img { width: 100%; height: 100%; object-fit: cover; }
  svg { width: 22px; height: 22px; }
</style>
