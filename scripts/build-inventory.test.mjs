import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync, symlinkSync, linkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { inventory, snapshot } from './build-inventory.mjs';

function fixture(t) {
    const dir = mkdtempSync(join(tmpdir(), 'build-inventory-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    mkdirSync(join(dir, 'assets'));
    for (const name of ['entry.js', 'lazy.js', 'style.css', 'font.woff2', 'old.js']) writeFileSync(join(dir, 'assets', name), 'fixture');
    writeFileSync(join(dir, 'manifest.json'), JSON.stringify({ entry: { file: 'assets/entry.js', dynamicImports: ['lazy'], css: ['assets/style.css'] }, lazy: { file: 'assets/lazy.js' } }));
    writeFileSync(join(dir, 'fonts-manifest.json'), JSON.stringify({ preloads: [{ file: 'assets/font.woff2' }] }));
    return dir;
}

test('protects manifest, lazy import, css and fonts and keeps unknown assets', t => {
    const result = inventory(fixture(t));
    assert.deepEqual(result.protected, ['assets/entry.js', 'assets/font.woff2', 'assets/lazy.js', 'assets/style.css']);
    assert.deepEqual(result.unclassified.map(x => x.file), ['assets/old.js']);
    assert.deepEqual(result.deletable, []);
});

test('rejects missing imports, traversal and damaged manifest', t => {
    const dir = fixture(t);
    for (const manifest of [{ entry: { file: 'assets/entry.js', imports: ['missing'] } }, { entry: { file: 'assets/../secret' } }, '{']) {
        writeFileSync(join(dir, 'manifest.json'), typeof manifest === 'string' ? manifest : JSON.stringify(manifest));
        assert.throws(() => inventory(dir));
    }
});

test('rejects symbolic links when supported', t => {
    const dir = fixture(t);
    try { symlinkSync(join(dir, 'assets/entry.js'), join(dir, 'assets/link.js')); }
    catch (e) { if (e.code === 'EPERM' || e.code === 'EACCES') return t.skip('symlink permission unavailable'); throw e; }
    assert.throws(() => inventory(dir));
});

test('rejects hardlinked assets rather than classifying them for cleanup', t => {
    const dir = fixture(t);
    try { linkSync(join(dir, 'assets/old.js'), join(dir, 'assets/other.js')); }
    catch (e) { if (e.code === 'EPERM' || e.code === 'EACCES') return t.skip('hard link permission unavailable'); throw e; }
    assert.throws(() => inventory(dir), /unsafe asset/i);
});

test('captures hash-based observation without marking unclassified assets for deletion', t => {
    const dir = fixture(t);
    const result = snapshot(dir, new Date('2027-01-01T00:00:00Z'));
    assert.equal(result.observed_at, '2027-01-01T00:00:00.000Z');
    assert.match(result.manifest_sha256, /^[0-9a-f]{64}$/);
    assert.equal(result.unclassified[0].file, 'assets/old.js');
    assert.match(result.unclassified[0].sha256, /^[0-9a-f]{64}$/);
    assert.throws(() => snapshot(dir, new Date('invalid')));
});
