import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, unlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { spawnSync } from 'node:child_process';
import { pathToFileURL } from 'node:url';
import { prepare, commit } from './build-history.mjs';
import { createHash } from 'node:crypto';
import { snapshot } from './build-inventory.mjs';
import { readDeploymentHistory } from './build-history-reader.mjs';

function build(path, name, evidence = true) {
    mkdirSync(join(path, 'assets'), { recursive: true });
    const content = 'data-build-recovery-version:' + name;
    writeFileSync(join(path, 'assets', name), content);
    writeFileSync(join(path, 'manifest.json'), JSON.stringify({ 'resources/js/app.ts': { file: 'assets/' + name } }));
    writeFileSync(join(path, 'fonts-manifest.json'), '{}');
    if (evidence) {
        const sha = createHash('sha256').update(content).digest('hex');
        writeFileSync(join(path, 'build-capabilities.json'), JSON.stringify({ version: 1, recovery: { version: 1, entry: 'assets/' + name, entry_sha256: sha, file: 'assets/' + name, sha256: sha } }));
    }
}
test('records before, incoming and verified published state atomically', t => {
    const dir = mkdtempSync(join(tmpdir(), 'history-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const current = join(dir, 'public/build'), staged = join(dir, 'staged');
    build(current, 'old.js'); build(staged, 'new.js');
    const id = prepare(dir, staged), base = join(dir, 'storage/app/private/build-history');
    assert.ok(existsSync(join(base, 'pending-' + id, 'before.json')));
    assert.throws(() => commit(dir, id), /differs/);
    assert.ok(!existsSync(join(base, 'committed-' + id)));
    build(current, 'new.js');
    commit(dir, id);
    const committed = join(base, 'committed-' + id);
    assert.ok(!existsSync(join(base, 'pending-' + id)));
    const before = JSON.parse(readFileSync(join(committed, 'before.json')));
    const after = JSON.parse(readFileSync(join(committed, 'after.json')));
    assert.equal(before.manifest['resources/js/app.ts'].file, 'assets/old.js');
    assert.equal(after.manifest['resources/js/app.ts'].file, 'assets/new.js');
    assert.equal(after.recovery.status, 'verified');
    for (const record of [before, after]) {
        const raw = Buffer.from(record.manifest_raw_base64, 'base64');
        assert.equal(createHash('sha256').update(raw).digest('hex'), record.manifest_sha256);
        assert.deepEqual(JSON.parse(raw.toString('utf8')), record.manifest);
        const fonts = Buffer.from(record.fonts_manifest_raw_base64, 'base64');
        assert.equal(createHash('sha256').update(fonts).digest('hex'), record.fonts_manifest_sha256);
    }
    assert.throws(() => commit(dir, id));
});

test('old evidence stays unknown; missing or damaged incoming evidence fails closed', t => {
    const dir = mkdtempSync(join(tmpdir(), 'history-evidence-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const current = join(dir, 'public/build'), staged = join(dir, 'staged');
    build(current, 'old.js', false); build(staged, 'new.js', false);
    assert.equal(snapshot(current).recovery.status, 'unknown');
    assert.throws(() => prepare(dir, staged), /evidence missing/);
    build(staged, 'new.js');
    writeFileSync(join(staged, 'build-capabilities.json'), '{');
    assert.throws(() => prepare(dir, staged));
    build(staged, 'new.js');
    writeFileSync(join(staged, 'assets/new.js'), 'changed');
    assert.throws(() => prepare(dir, staged), /mismatch/);
    build(staged, 'new.js');
    const id = prepare(dir, staged);
    build(current, 'new.js');
    unlinkSync(join(current, 'build-capabilities.json'));
    assert.throws(() => commit(dir, id), /differs/);
    assert.ok(!existsSync(join(dir, 'storage/app/private/build-history', 'committed-' + id)));
});

test('history reader marks old records unknown and rejects damaged new evidence', t => {
    const dir = mkdtempSync(join(tmpdir(), 'history-reader-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const current = join(dir, 'public/build'), staged = join(dir, 'staged');
    build(current, 'old.js'); build(staged, 'new.js');
    const id = prepare(dir, staged);
    build(current, 'new.js');
    commit(dir, id);
    const root = join(dir, 'storage/app/private/build-history');
    const path = join(root, 'committed-' + id, 'after.json');
    const good = JSON.parse(readFileSync(path));
    assert.equal(readDeploymentHistory(root)[0].after.history_integrity, 'verified');
    const bad = { ...good, manifest_sha256: '0'.repeat(64) };
    writeFileSync(path, JSON.stringify(bad));
    assert.throws(() => readDeploymentHistory(root), /mismatch/);
    const legacy = { ...good };
    delete legacy.manifest_raw_base64; delete legacy.fonts_manifest_raw_base64;
    const incomingPath = join(root, 'committed-' + id, 'incoming.json');
    const oldIncoming = JSON.parse(readFileSync(incomingPath));
    delete oldIncoming.manifest_raw_base64; delete oldIncoming.fonts_manifest_raw_base64;
    writeFileSync(path, JSON.stringify(legacy));
    writeFileSync(incomingPath, JSON.stringify(oldIncoming));
    assert.equal(readDeploymentHistory(root)[0].after.recovery.status, 'unknown');
});

test('interrupted deployment leaves prior committed history intact', t => {
    if (process.platform === 'win32') return t.skip('SIGKILL requires Linux');
    const dir = mkdtempSync(join(tmpdir(), 'history-crash-'));
    t.after(() => rmSync(dir, { recursive: true, force: true }));
    const current = join(dir, 'public/build'), staged = join(dir, 'staged');
    build(current, 'old.js'); build(staged, 'old.js');
    const first = prepare(dir, staged);
    commit(dir, first);
    build(staged, 'new.js');
    const moduleUrl = pathToFileURL(join(process.cwd(), 'scripts/build-history.mjs')).href;
    const code = `import { prepare } from ${JSON.stringify(moduleUrl)}; prepare(process.argv[1], process.argv[2]); process.kill(process.pid, 'SIGKILL');`;
    const child = spawnSync(process.execPath, ['--input-type=module', '-e', code, dir, staged]);
    assert.equal(child.signal, 'SIGKILL');
    const history = join(dir, 'storage/app/private/build-history');
    assert.ok(existsSync(join(history, 'committed-' + first, 'after.json')));
    const names = readdirSync(history).filter(name => name.startsWith('pending-'));
    assert.equal(names.length, 1);
    assert.ok(!existsSync(join(history, names[0], 'after.json')));
});
