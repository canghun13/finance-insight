import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdtempSync, mkdirSync, readFileSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { prepare, commit } from './build-history.mjs';
import { plan } from './build-cleanup-plan.mjs';

const now = Date.parse('2028-01-01T00:00:00Z');
const date = days => new Date(now - days * 86400000).toISOString();
function build(dir, name) {
    mkdirSync(join(dir, 'assets'), { recursive: true });
    const text = 'data-build-recovery-version:' + name;
    const hash = createHash('sha256').update(text).digest('hex');
    writeFileSync(join(dir, 'assets', name + '.js'), text);
    writeFileSync(join(dir, 'manifest.json'), JSON.stringify({ 'resources/js/app.ts': { file: 'assets/' + name + '.js' } }));
    writeFileSync(join(dir, 'fonts-manifest.json'), '{}');
    writeFileSync(join(dir, 'build-capabilities.json'), JSON.stringify({ version: 1, recovery: { version: 1, entry: 'assets/' + name + '.js', entry_sha256: hash, file: 'assets/' + name + '.js', sha256: hash } }));
    return hash;
}

test('plans old observed assets and fails closed for damaged history', t => {
    const root = mkdtempSync(join(tmpdir(), 'cleanup-plan-'));
    t.after(() => rmSync(root, { recursive: true, force: true }));
    const active = join(root, 'public/build'), stage = join(root, 'stage');
    const oldHash = build(active, 'a');
    for (const [index, name] of ['b', 'c', 'd', 'e'].entries()) {
        build(stage, name);
        const id = prepare(root, stage);
        build(active, name);
        commit(root, id);
        const dir = join(root, 'storage/app/private/build-history/committed-' + id);
        for (const name of ['before.json', 'incoming.json', 'after.json']) {
            const path = join(dir, name), data = JSON.parse(readFileSync(path, 'utf8'));
            data.observed_at = date([200, 150, 100, 5][index]);
            writeFileSync(path, JSON.stringify(data));
        }
    }
    const observation = join(root, 'storage/app/private/build-asset-observations.json');
    writeFileSync(observation, JSON.stringify({ version: 1, items: [{ file: 'assets/a.js', sha256: oldHash, observed_at: date(200) }] }));
    const result = plan(root, now);
    assert.equal(result.decisions.find(x => x.file === 'assets/a.js').reason, 'eligible');
    assert.equal(result.decisions.find(x => x.file === 'assets/c.js').reason, 'protected_deployment');
    assert.ok(result.protected.some(x => x.file === 'assets/e.js'));
    const capability = join(active, 'build-capabilities.json');
    const original = readFileSync(capability, 'utf8');
    writeFileSync(capability, original + ' ');
    assert.throws(() => plan(root, now), /evidence differs/);
    writeFileSync(capability, original);
    writeFileSync(observation, '{');
    assert.throws(() => plan(root, now));
});
