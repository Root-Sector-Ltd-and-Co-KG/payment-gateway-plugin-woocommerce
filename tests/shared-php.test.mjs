import { test } from 'node:test';
import assert from 'node:assert/strict';
import { canonicalSections, checkShared, syncShared } from '../scripts/shared-php.mjs';

const canonical = canonicalSections();
const original = `<?php\n// adapter before\n${Object.values(canonical).join('\n// local adapter\n')}\n// adapter after\n`;

test('shared PHP checks all methods and repairs only the marked sections', () => {
  checkShared(original);
  const literal = Object.fromEntries(Object.entries(canonical).map(([name, body]) => [name, body.replace('    // END', "    // literal $& $` $' $$\n    // END")]));
  assert.equal(syncShared(original, literal), `<?php\n// adapter before\n${Object.values(literal).join('\n// local adapter\n')}\n// adapter after\n`);
  for (const [name, body] of Object.entries(canonical)) {
    const changed = original.replace(body, body.replace('    public static', '    public  static').replace('    private static', '    private  static'));
    assert.throws(() => checkShared(changed), /Shared PHP differs/, name);
    assert.equal(syncShared(changed, canonical), original);
  }
});

test('shared PHP refuses missing, duplicated and reversed markers before synchronization', () => {
  for (const [name, body] of Object.entries(canonical)) {
    assert.throws(() => checkShared(original.replace(`BEGIN SHARED ${name}`, 'MISSING')), /markers/);
    assert.throws(() => syncShared(original + body, canonical), /markers/);
    const reversed = original.replace(`BEGIN SHARED ${name}`, `TEMP ${name}`).replace(`END SHARED ${name}`, `BEGIN SHARED ${name}`).replace(`TEMP ${name}`, `END SHARED ${name}`);
    assert.throws(() => syncShared(reversed, canonical), /reversed/);
  }
});
