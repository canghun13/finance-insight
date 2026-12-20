import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';

const script = join(dirname(fileURLToPath(import.meta.url)), 'dev-sync.mjs');
const tempRoot = resolve(tmpdir());
const fixture = mkdtempSync(join(tempRoot, 'finance-insight-sync-test-'));
const outside = mkdtempSync(join(tempRoot, 'finance-insight-sync-external-'));

function run(program, args, options = {}) {
    const result = spawnSync(program, args, { cwd: fixture, encoding: 'utf8', ...options });
    assert.equal(result.status, 0, `${program}: ${result.error || result.stderr}`);
    return result.stdout;
}
function git(...args) { return run('git', args); }
function put(path, content = 'test') {
    const target = join(fixture, path);
    mkdirSync(dirname(target), { recursive: true });
    writeFileSync(target, content);
}
function sync(...args) { return run(process.execPath, [join(fixture, 'scripts', 'dev-sync.mjs'), ...args]); }

try {
    mkdirSync(join(fixture, 'scripts'));
    copyFileSync(script, join(fixture, 'scripts', 'dev-sync.mjs'));
    git('init', '-q');
    put('.gitignore', 'ignored-new.txt\n.env\n');
    put('staged.txt', 'staged');
    put('unstaged.txt', 'before');
    put('deleted.txt', 'to be removed');
    put('.env', 'private');
    put('vendor/tracked.php');
    put('public/build/tracked.js');
    put('keys/private.pem');
    git('add', '.gitignore', 'staged.txt', 'unstaged.txt', 'deleted.txt');
    git('add', '-f', '.env');
    git('add', '-f', 'vendor/tracked.php', 'public/build/tracked.js', 'keys/private.pem');
    put('unstaged.txt', 'after');
    rmSync(join(fixture, 'deleted.txt'));
    put('untracked.txt');
    put('ignored-new.txt');
    put('한글 폴더/공백 파일.txt');
    put('storage/logs/private.txt');
    put('database/test.sqlite');
    put('nested/.env.production');
    put('secrets/token.txt');
    put('token.txt');
    put('custom/skip.txt');
    put('.vscode/sftp.json', JSON.stringify({ ignore: ['/custom/*'] }));
    writeFileSync(join(outside, 'outside.txt'), 'private');
    symlinkSync(outside, join(fixture, 'outside-link'), process.platform === 'win32' ? 'junction' : 'dir');

    await test('dry run lists staged, unstaged and untracked files once and never connects', () => {
        const output = sync('--dry-run');
        for (const path of ['staged.txt', 'unstaged.txt', 'untracked.txt', '한글 폴더/공백 파일.txt']) {
            assert.match(output, new RegExp(`\\[UPLOAD\\] ${path.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(?:\\r?\\n)`));
        }
        assert.equal(output.split('[UPLOAD] unstaged.txt').length - 1, 1);
        assert.match(output, /\[DELETED: no remote deletion\] deleted\.txt/);
        assert.match(output, /\[EXCLUDE\] \.env \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] vendor\/tracked\.php \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] public\/build\/tracked\.js \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] keys\/private\.pem \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] storage\/logs \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] database\/test\.sqlite \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] nested\/\.env\.production \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] secrets \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] token\.txt \(safety rule\)/);
        assert.match(output, /\[EXCLUDE\] custom\/skip\.txt \(SFTP ignore\)/);
        assert.match(output, /\[EXCLUDE\] outside-link\/? \((?:symbolic link|invalid path)\)/);
        assert.doesNotMatch(output, /outside\.txt/);
        assert.doesNotMatch(output, /ignored-new\.txt/);
        assert.match(output, /no server connection/);
    });

    await test('tar preserves Korean and space-containing paths', () => {
        const archive = spawnSync('tar', ['-cf', '-', '--', './한글 폴더/공백 파일.txt'], {
            cwd: fixture, maxBuffer: 1024 * 1024,
        });
        assert.equal(archive.status, 0, String(archive.error || archive.stderr));
        const extracted = spawnSync('tar', ['-xOf', '-', './한글 폴더/공백 파일.txt'], {
            cwd: fixture, input: archive.stdout, maxBuffer: 1024 * 1024,
        });
        assert.equal(extracted.status, 0, String(extracted.error || extracted.stderr));
        assert.equal(extracted.stdout.toString(), 'test');
    });

    await test('unknown arguments fail without connecting', () => {
        const result = spawnSync(process.execPath, [join(fixture, 'scripts', 'dev-sync.mjs'), '--unknown'], { cwd: fixture, encoding: 'utf8' });
        assert.notEqual(result.status, 0);
        assert.match(result.stderr, /Usage:/);
    });

    await test('an empty repository exits successfully without connecting', () => {
        const empty = join(fixture, 'empty-repo');
        mkdirSync(join(empty, 'scripts'), { recursive: true });
        copyFileSync(script, join(empty, 'scripts', 'dev-sync.mjs'));
        run('git', ['init', '-q'], { cwd: empty });
        writeFileSync(join(empty, '.git', 'info', 'exclude'), 'scripts/\n');
        const output = run(process.execPath, [join(empty, 'scripts', 'dev-sync.mjs'), '--dry-run'], { cwd: empty });
        assert.match(output, /No files to upload/);
    });
} finally {
    const rel = relative(tempRoot, fixture);
    if (!rel || rel.startsWith(`..${sep}`) || rel === '..' || !rel.startsWith('finance-insight-sync-test-')) throw new Error('Unsafe test cleanup');
    rmSync(fixture, { recursive: true, force: true });
    const outsideRel = relative(tempRoot, outside);
    if (!outsideRel || outsideRel.startsWith(`..${sep}`) || outsideRel === '..' || !outsideRel.startsWith('finance-insight-sync-external-')) throw new Error('Unsafe external test cleanup');
    rmSync(outside, { recursive: true, force: true });
}
