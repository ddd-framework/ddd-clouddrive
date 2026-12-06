import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { describe, it } from 'node:test';
import { fileURLToPath } from 'node:url';

import * as mainEntry from '../index.ts';
import * as uploadModule from '../screen/upload.ts';
import * as pureEntry from './index.ts';

const pureDirectory = dirname(fileURLToPath(import.meta.url));
const packageDirectory = resolve(pureDirectory, '..', '..');

/** Specifiers of every import and re-export of a source file, type-only ones included. */
const IMPORT_PATTERN = /(?:^|[\s;])(?:import|export)\s*(?:type\s+)?(?:[^'"()]*?\sfrom\s*)?['"]([^'"]+)['"]/g;

/** The package specifiers a source file reaches, its own relative imports followed. */
const packagesReachedFrom = (entryFile: string): { files: Set<string>; packages: Set<string> } => {
  const files = new Set<string>();
  const packages = new Set<string>();
  const queue = [entryFile];
  while (queue.length > 0) {
    const file = queue.pop()!;
    if (files.has(file)) continue;
    files.add(file);
    for (const match of readFileSync(file, 'utf-8').matchAll(IMPORT_PATTERN)) {
      const specifier = match[1]!;
      if (specifier.startsWith('.')) queue.push(resolve(dirname(file), specifier));
      else packages.add(specifier);
    }
  }
  return { files, packages };
};

describe('./pure', () => {
  it('imports no package at all: no react, no lucide-react, no @mgamadeus/ddd-admin-ui, no RTK', () => {
    const { files, packages } = packagesReachedFrom(join(pureDirectory, 'index.ts'));
    assert.deepEqual([...packages], []);
    // the walk did follow the entry's files
    assert.ok([...files].some(file => file.endsWith('requests.ts')));
    assert.ok([...files].some(file => file.endsWith('upload.ts')));
    assert.ok([...files].every(file => !file.endsWith('.tsx')));
  });

  it('hands out the same request builders as the main entry and the upload sender of the screen', () => {
    assert.equal(pureEntry.buildCloudDriveRequests, mainEntry.buildCloudDriveRequests);
    assert.equal(pureEntry.defaultExternalApiPrefixOf, mainEntry.defaultExternalApiPrefixOf);
    assert.equal(pureEntry.sendDriveUpload, uploadModule.sendDriveUpload);
    assert.equal(pureEntry.driveUploadIdempotencyKeyOf, uploadModule.driveUploadIdempotencyKeyOf);
    assert.deepEqual(pureEntry.buildCloudDriveRequests('/api/drive/').node({ driveNodeId: 7 }), { url: '/api/drive/nodes/7' });
  });

  it('carries no api injection, hook or component', () => {
    const names = Object.keys(pureEntry);
    for (const name of ['createCloudDriveApi', 'createStaticCloudDriveApi', 'cloudDriveEndpointDefinitions', 'CloudDriveScreen']) {
      assert.ok(!names.includes(name), `${name} is not part of ./pure`);
    }
  });

  it('is built and exported as a subpath of the package', () => {
    const manifest = JSON.parse(readFileSync(join(packageDirectory, 'package.json'), 'utf-8')) as { exports: Record<string, unknown> };
    assert.deepEqual(manifest.exports['./pure'], { types: './dist/pure/index.d.ts', import: './dist/pure/index.js' });
    assert.match(readFileSync(join(packageDirectory, 'tsup.config.ts'), 'utf-8'), /'pure\/index': 'src\/pure\/index\.ts'/);
  });
});
