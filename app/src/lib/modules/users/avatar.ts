import { writable } from 'svelte/store';

// Client-side invalidation only: no identity, file, token or URL in shared state.
const revision = writable(0);
export const avatarRevision = { subscribe: revision.subscribe };
export function invalidateAccountAvatar(): void {
  revision.update(value => value + 1);
}
