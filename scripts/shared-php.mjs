import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
export const sections = Object.freeze({
  'CHECKOUT AMOUNTS': 'woocommerce-payment-gateway-app.php',
  'CHECKOUT TOTALS': 'woocommerce-payment-gateway-app.php',
  'API ERROR HELPERS': 'includes/class-payment-gateway-app-api-error-context.php',
});

export function section(source, name) {
  const start = `    // BEGIN SHARED ${name}\n`;
  const end = `    // END SHARED ${name}\n`;
  if (source.split(start).length !== 2 || source.split(end).length !== 2) {
    throw new Error(`Shared ${name} requires exactly one pair of markers`);
  }
  const from = source.indexOf(start), to = source.indexOf(end);
  if (to < from) throw new Error(`Shared ${name} markers are reversed`);
  return source.slice(from, to + end.length);
}

export function syncShared(source, canonical) {
  for (const [name, body] of Object.entries(canonical)) {
    source = source.replace(section(source, name), () => body);
  }
  return source;
}

export function canonicalSections() {
  return Object.fromEntries(Object.entries(sections).map(([name, file]) =>
    [name, section(fs.readFileSync(path.join(root, file), 'utf8'), name)]));
}

export function checkShared(source, canonical = canonicalSections()) {
  if (syncShared(source, canonical) !== source) throw new Error('Shared PHP differs from the pinned WooCommerce source');
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
  try {
    const [mode, file, ...extra] = process.argv.slice(2);
    if (!['check', 'sync'].includes(mode) || !file || extra.length) throw new Error('Usage: node scripts/shared-php.mjs check|sync <aMember PHP file>');
    const source = fs.readFileSync(file, 'utf8');
    if (mode === 'check') checkShared(source);
    else fs.writeFileSync(file, syncShared(source, canonicalSections()));
    console.log(`Shared PHP ${mode} passed`);
  } catch (error) {
    console.error(error.message);
    process.exitCode = 1;
  }
}
