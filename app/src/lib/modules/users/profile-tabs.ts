import type { Component } from 'svelte';

export type ProfileTabInstance = { canLeave: () => boolean };
export type ProfileTabExtension = {
  id: string;
  title: (language: string) => string;
  available: () => Promise<boolean>;
  component: Component<{ language: string }, ProfileTabInstance>;
};

/** Installation alone never authorizes or exposes a profile extension. */
export async function availableProfileTabs(extensions: ProfileTabExtension[]): Promise<ProfileTabExtension[]> {
  const valid = extensions.filter(extension =>
    /^[a-z][a-z0-9-]{0,31}$/.test(extension.id)
    && !['details', 'security', 'consents'].includes(extension.id)
    && extensions.filter(candidate => candidate.id === extension.id).length === 1
  );
  const results = await Promise.all(valid.map(async extension => {
    try { return await extension.available() === true ? extension : null; }
    catch { return null; }
  }));
  return results.filter((extension): extension is ProfileTabExtension => extension !== null);
}
