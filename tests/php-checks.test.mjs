import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const workflow = fs.readFileSync(path.join(root,'.github/workflows/validate-release-controls.yml'),'utf8');

test('all declared PHP versions run isolated full-source checks with maintained dependency pins', () => {
  assert.match(workflow,/php: \['8\.1', '8\.2', '8\.3', '8\.4', '8\.5', '8\.6'\]/);
  assert.match(workflow,/--no-interaction --no-plugins --no-scripts --prefer-dist/);
  assert.match(workflow,/--network none --read-only --tmpfs \/tmp:rw,noexec,nosuid/);
  assert.match(workflow,/--volume "\$PWD:\/plugin:ro"/);
  assert.match(workflow,/sh scripts\/check-php\.sh \/plugin woocommerce/);
  for (const version of ['8.1','8.2','8.3','8.4','8.5','8.6']) {
    const pin=fs.readFileSync(path.join(root,'dev/php',version,'Dockerfile'),'utf8');
    assert.match(pin,new RegExp(`^FROM docker\\.io/library/php:${version.replace('.','\\.')}\\.[0-9]+-cli-alpine@sha256:[a-f0-9]{64}\\n$`));
  }
  const updates=fs.readFileSync(path.join(root,'.github/dependabot.yml'),'utf8');
  assert(updates.includes('directories:\n      - /dev/php/*\n'));
  for(const directory of ['/dev/composer','/dev'])assert(updates.includes(`directory: ${directory}\n`));
  const composer=JSON.parse(fs.readFileSync(path.join(root,'dev/composer.json'),'utf8'));
  assert.equal(composer.config['allow-plugins'],false);
  const lock=JSON.parse(fs.readFileSync(path.join(root,'dev/composer.lock'),'utf8'));
  for(const [name,version] of Object.entries(composer['require-dev']))assert(lock['packages-dev'].some(p=>p.name===name&&p.version.replace(/^v/,'')===version));
});

test('PHP runner propagates syntax, intermediate contract and analysis failures', () => {
  const temporary=fs.mkdtempSync(path.join(os.tmpdir(),'pg582-checks-'));
  try {
    const script=path.join(temporary,'scripts/check-php.sh'), plugin=path.join(temporary,'plugin'), bin=path.join(temporary,'bin');
    for (const folder of [path.dirname(script),plugin,bin,path.join(plugin,'scripts'),path.join(plugin,'tests')])fs.mkdirSync(folder,{recursive:true});
    fs.copyFileSync(path.join(root,'scripts/check-php.sh'),script);
    fs.writeFileSync(path.join(plugin,'woocommerce-payment-gateway-app.php'),'<?php');
    const syntax=path.join(plugin,'scripts/broken.php');fs.writeFileSync(syntax,'<?php');
    for(const name of ['01.test.php','02.test.php'])fs.writeFileSync(path.join(plugin,'tests',name),'<?php');
    fs.writeFileSync(path.join(bin,'php'),`#!/bin/sh\nprintf '%s\\n' "$*" >> "$CHECK_LOG"\ncase "$CHECK_FAIL:$*" in\n  syntax:-l*broken.php*|contract:/*/01.test.php|phpcs:*vendor/bin/phpcs*|phpstan:*vendor/bin/phpstan*) exit 7;;\nesac\n`,{mode:0o755});
    const log=path.join(temporary,'calls');
    for(const failure of ['syntax','contract','phpcs','phpstan','']) {
      fs.writeFileSync(log,'');
      const run=spawnSync('sh',[script,plugin,'woocommerce'],{encoding:'utf8',env:{...process.env,PATH:`${bin}:${process.env.PATH}`,CHECK_FAIL:failure,CHECK_LOG:log}});
      assert.equal(run.status===0,failure==='',failure||'successful invocation');
      const calls=fs.readFileSync(log,'utf8');
      if(failure==='syntax')assert(!calls.includes('vendor/bin/phpcs'));
      if(failure==='contract') {
        assert(calls.split('\n').includes(path.join(plugin,'tests/01.test.php')));
        assert(!calls.split('\n').includes(path.join(plugin,'tests/02.test.php')));
      }
      if(failure==='phpcs')assert(!calls.includes('vendor/bin/phpstan'));
      if(!failure) {
        assert(calls.includes('shared-contract.test.php'));
        assert(calls.includes('vendor/bin/phpstan analyse'));
        assert(calls.includes('woocommerce-payment-gateway-app.php'));
      }
    }
  } finally { fs.rmSync(temporary,{recursive:true,force:true}); }
});
