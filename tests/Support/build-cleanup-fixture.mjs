import { createHash } from 'node:crypto';
import { mkdirSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { tmpdir } from 'node:os';
import { prepare, commit } from '../../scripts/build-history.mjs';

const root = resolve(process.argv[2] || '');
if (realpathSync(root) !== root || dirname(root) !== realpathSync(tmpdir()) || !root.split(/[\\/]/).at(-1).startsWith('fi-cleanup-')) throw new Error('Unsafe fixture root');
const now = Date.now(), date = days => new Date(now - days * 86400000).toISOString();
function build(dir, name) {
    mkdirSync(join(dir, 'assets'), { recursive: true });
    const text = 'data-build-recovery-version:' + name;
    const sha = createHash('sha256').update(text).digest('hex');
    writeFileSync(join(dir, 'assets', name + '.js'), text);
    writeFileSync(join(dir, 'manifest.json'), JSON.stringify({ 'resources/js/app.ts': { file: 'assets/' + name + '.js' } }));
    writeFileSync(join(dir, 'fonts-manifest.json'), '{}');
    writeFileSync(join(dir, 'build-capabilities.json'), JSON.stringify({ version: 1, recovery: { version: 1, entry: 'assets/' + name + '.js', entry_sha256: sha, file: 'assets/' + name + '.js', sha256: sha } }));
    return sha;
}
const active = join(root, 'public/build'), staged = join(root, 'staged');
const hash = build(active, 'a');
for (const [index, name] of ['b', 'c', 'd', 'e'].entries()) {
    build(staged, name);
    const id = prepare(root, staged);
    build(active, name);
    commit(root, id);
    const dir = join(root, 'storage/app/private/build-history/committed-' + id);
    for (const item of ['before.json', 'incoming.json', 'after.json']) {
        const path = join(dir, item), record = JSON.parse(readFileSync(path, 'utf8'));
        record.observed_at = date([200, 150, 100, 5][index]);
        if (index === 0) { delete record.manifest_raw_base64; delete record.fonts_manifest_raw_base64; }
        writeFileSync(path, JSON.stringify(record));
    }
}
writeFileSync(join(root, 'storage/app/private/build-asset-observations.json'), JSON.stringify({ version: 1, items: [{ file: 'assets/a.js', sha256: hash, observed_at: date(200) }] }));
