import { closeSync, constants, existsSync, fsyncSync, lstatSync, mkdirSync, openSync, readFileSync, realpathSync, renameSync, writeFileSync } from 'node:fs';
import { createHash, randomBytes } from 'node:crypto';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { snapshot } from './build-inventory.mjs';

function historyRoot(project) {
    project = resolve(project);
    if (realpathSync(project) !== project) throw new Error('Unsafe project path');
    let path = project;
    for (const part of ['storage', 'app', 'private', 'build-history']) {
        path = join(path, part);
        try { mkdirSync(path, { mode: 0o700 }); } catch (e) { if (e.code !== 'EEXIST') throw e; }
        if (lstatSync(path).isSymbolicLink() || !lstatSync(path).isDirectory() || realpathSync(path) !== path) throw new Error('Unsafe history directory');
    }
    return path;
}

function capture(build) {
    const data = snapshot(build);
    const manifest = readFileSync(join(build, 'manifest.json'));
    const fonts = readFileSync(join(build, 'fonts-manifest.json'));
    const hash = bytes => createHash('sha256').update(bytes).digest('hex');
    if (hash(manifest) !== data.manifest_sha256 || hash(fonts) !== data.fonts_manifest_sha256) throw new Error('Manifest changed during capture');
    return { ...data, manifest: JSON.parse(manifest.toString('utf8')), fonts_manifest: JSON.parse(fonts.toString('utf8')),
        manifest_raw_base64: manifest.toString('base64'), fonts_manifest_raw_base64: fonts.toString('base64') };
}

function writeExclusive(path, data) {
    const fd = openSync(path, constants.O_WRONLY | constants.O_CREAT | constants.O_EXCL | (constants.O_NOFOLLOW || 0), 0o600);
    try { writeFileSync(fd, JSON.stringify(data)); fsyncSync(fd); } finally { closeSync(fd); }
}

function syncDir(path) {
    // Windows does not support fsync on directory handles; production runs on Linux.
    if (process.platform === 'win32') return;
    const fd = openSync(path, constants.O_RDONLY);
    try { fsyncSync(fd); } finally { closeSync(fd); }
}

export function prepare(project, incoming) {
    const history = historyRoot(project);
    const before = capture(join(resolve(project), 'public', 'build'));
    const staged = capture(resolve(incoming));
    if (staged.recovery.status !== 'verified') throw new Error('Incoming recovery evidence missing');
    const id = randomBytes(16).toString('hex');
    const pending = join(history, 'pending-' + id);
    mkdirSync(pending, { mode: 0o700 });
    writeExclusive(join(pending, 'before.json'), before);
    writeExclusive(join(pending, 'incoming.json'), staged);
    syncDir(pending); syncDir(history);
    return id;
}

export function commit(project, id) {
    if (!/^[a-f0-9]{32}$/.test(id)) throw new Error('Invalid history id');
    const history = historyRoot(project), pending = join(history, 'pending-' + id), committed = join(history, 'committed-' + id);
    if (lstatSync(pending).isSymbolicLink() || !lstatSync(pending).isDirectory() || realpathSync(pending) !== pending || existsSync(committed)) throw new Error('Unsafe pending history');
    const incomingPath = join(pending, 'incoming.json');
    if (lstatSync(incomingPath).isSymbolicLink() || !lstatSync(incomingPath).isFile()) throw new Error('Unsafe history record');
    const incoming = JSON.parse(readFileSync(incomingPath, 'utf8'));
    const after = capture(join(resolve(project), 'public', 'build'));
    if (incoming.manifest_sha256 !== after.manifest_sha256 || incoming.fonts_manifest_sha256 !== after.fonts_manifest_sha256 || JSON.stringify(incoming.referenced) !== JSON.stringify(after.referenced) || JSON.stringify(incoming.recovery) !== JSON.stringify(after.recovery)) throw new Error('Published build differs from staged build');
    writeExclusive(join(pending, 'after.json'), after);
    syncDir(pending);
    renameSync(pending, committed);
    syncDir(history);
    return id;
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        const [, , action, project, value] = process.argv;
        if (process.argv.length !== 5 || !['prepare', 'commit'].includes(action)) throw new Error('Usage: build-history.mjs prepare PROJECT STAGED_BUILD | commit PROJECT ID');
        console.log(action === 'prepare' ? prepare(project, value) : commit(project, value));
    } catch (e) { console.error('[FAIL] ' + e.message); process.exitCode = 1; }
}
