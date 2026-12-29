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

describe('users BO page hierarchy', () => {
  for (const route of ["users"]) {
    it('uses the host page hierarchy on ' + route, () => {
      const page = readFileSync(new URL('./routes/' + route + '/+page.svelte', import.meta.url), 'utf8');
      expect(page).toMatch(/class="[^"]*\bbo-page\b/);
      expect(page).toContain('bo-page-heading');
      expect(page).toMatch(/<h1\s+class="bo-page-title"/);
      expect(page).toMatch(/<p\s+class="bo-page-description"/);
      expect(page).not.toMatch(/max-width:\s*(?:1160|1200|1400|1440)px/);
      expect(page).not.toContain('bo-page-wide');
    });
  }
});
