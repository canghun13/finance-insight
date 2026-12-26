import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { mkdtempSync, mkdirSync, copyFileSync, readFileSync, readdirSync, rmSync, writeFileSync, openSync, closeSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { buildDeployCommand } from './build-deploy-command.mjs';

function build(dir, name) {
    mkdirSync(join(dir, 'assets'), { recursive: true });
    const text = 'data-build-recovery-version:' + name;
    const sha = createHash('sha256').update(text).digest('hex');
    writeFileSync(join(dir, 'assets', name + '.js'), text);
    writeFileSync(join(dir, 'manifest.json'), JSON.stringify({ 'resources/js/app.ts': { file: 'assets/' + name + '.js' } }));
    writeFileSync(join(dir, 'fonts-manifest.json'), '{}');
    writeFileSync(join(dir, 'build-capabilities.json'), JSON.stringify({ version: 1, recovery: { version: 1, entry: 'assets/' + name + '.js', entry_sha256: sha, file: 'assets/' + name + '.js', sha256: sha } }));
}

test('real server deployment sequence retains lock after launcher SIGKILL until transfer finishes', async t => {
    if (process.platform !== 'linux') return t.skip('Linux flock required');
    const root = mkdtempSync(join(tmpdir(), 'deploy-crash-'));
    t.after(() => rmSync(root, { recursive: true, force: true }));
    const active = join(root, 'public/build'), staged = join(root, 'staged');
    mkdirSync(join(root, 'scripts'), { recursive: true });
    mkdirSync(join(root, 'storage/framework/cache'), { recursive: true });
    for (const name of ['build-history.mjs', 'build-inventory.mjs']) copyFileSync(resolve('scripts', name), join(root, 'scripts', name));
    build(active, 'old'); build(staged, 'new');
    const archive = spawnSync('tar', ['-cf', '-', '-C', staged, 'assets', 'manifest.json', 'fonts-manifest.json', 'build-capabilities.json']);
    assert.equal(archive.status, 0);
    const archivePath = join(root, 'fixture.tar'), fifo = join(root, 'transfer.fifo');
    writeFileSync(archivePath, archive.stdout);
    assert.equal(spawnSync('mkfifo', [fifo]).status, 0);
    const fd = openSync(fifo, 'r+');
    const lock = join(root, 'storage/framework/cache/build-deployment.lock');
    const child = spawn('flock', ['-n', lock, 'bash', '-c', buildDeployCommand(root)], { stdio: [fd, 'ignore', 'pipe'] });
    const feeder = spawn('bash', ['-c', 'head -c 512 "$1"; sleep 2; tail -c +513 "$1"', '_', archivePath], { stdio: ['ignore', fd, 'pipe'] });
    closeSync(fd);
    t.after(() => { if (!feeder.killed) feeder.kill('SIGKILL'); if (!child.killed) child.kill('SIGKILL'); });
    let error = '';
    child.stderr.on('data', chunk => { error += chunk; });
    await new Promise(resolveWait => setTimeout(resolveWait, 300));
    assert.equal(spawnSync('flock', ['-n', lock, 'true']).status, 1);
    child.kill('SIGKILL');
    await new Promise(resolveWait => setTimeout(resolveWait, 100));
    assert.equal(spawnSync('flock', ['-n', lock, 'true']).status, 1, 'child must retain lock');
    const deadline = Date.now() + 15000;
    let released = false;
    while (Date.now() < deadline) {
        await new Promise(resolveWait => setTimeout(resolveWait, 100));
        if (spawnSync('flock', ['-n', lock, 'true']).status === 0) { released = true; break; }
    }
    assert.ok(released, error);
    const manifest = JSON.parse(readFileSync(join(active, 'manifest.json'), 'utf8'));
    assert.equal(manifest['resources/js/app.ts'].file, 'assets/new.js');
    const history = join(root, 'storage/app/private/build-history');
    assert.equal(readdirSync(history).filter(name => name.startsWith('committed-')).length, 1);
});
