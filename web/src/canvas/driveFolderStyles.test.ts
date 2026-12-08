import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { describe, it } from 'node:test';

const stylesheet = readFileSync(new URL('./DriveFolderConversationWidget.module.css', import.meta.url), 'utf-8');
const widgetSource = readFileSync(new URL('./DriveFolderConversationWidget.tsx', import.meta.url), 'utf-8');
const webReadme = readFileSync(new URL('../../README.md', import.meta.url), 'utf-8');

/** The stylesheet's rules without its comments. */
const rules = stylesheet.replace(/\/\*[\s\S]*?\*\//g, '');

describe('the styles of the DriveFolder card', () => {
  it('styles the card with the package stylesheet, not with Tailwind class names', () => {
    assert.doesNotMatch(widgetSource, /className=["'`]/, 'every className comes from the CSS module');
    assert.match(widgetSource, /from '\.\/DriveFolderConversationWidget\.module\.css'/);
  });

  it('hard-codes no colour: every colour is a role with a neutral default', () => {
    assert.doesNotMatch(rules, /#[0-9a-fA-F]{3,8}\b/);
    assert.doesNotMatch(rules, /\b(?:rgb|rgba|hsl|hsla|oklch|lab|lch)\(/);
    for (const [, property, value] of rules.matchAll(/(?:^|\n)\s*(color|background|outline-color)\s*:\s*([^;]+);/g)) {
      assert.match(value, /^var\(--clouddrive-/, `${property}: ${value} reads a --clouddrive-* role first`);
    }
  });

  it('documents every data-slot of the card in the stylesheet and the README', () => {
    const slots = [...new Set([...widgetSource.matchAll(/data-slot="([a-z-]+)"/g)].map(match => match[1]))];
    assert.ok(slots.length >= 6);
    for (const slot of slots) {
      assert.ok(stylesheet.includes(`\`${slot}\``), `${slot} in the stylesheet's header`);
      assert.ok(webReadme.includes(`\`${slot}\``), `${slot} in web/README.md`);
    }
    for (const role of new Set([...rules.matchAll(/var\((--clouddrive-[a-z-]+)/g)].map(match => match[1]))) {
      assert.ok(webReadme.includes(`\`${role}\``), `${role} in web/README.md`);
    }
  });
});
