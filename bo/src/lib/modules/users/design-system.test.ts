import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

const source = readFileSync(new URL('./routes/users/+page.svelte', import.meta.url), 'utf8');
const styles = source.split('<style>')[1];

describe('users BO form design system', () => {
  it('uses the host primitives without overriding native specialized controls', () => {
    expect(source).toContain('bo-form');
    expect(source).toContain('bo-label');
    expect(source).toMatch(/<input\s+class="bo-control"\s+id="user-email"/);
    expect(source).toMatch(/<input\s+class="bo-control"\s+id="edit-user-email"/);
    expect(styles).not.toMatch(/\.modal-form input\s*\{/);
  });
});
