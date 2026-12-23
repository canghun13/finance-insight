import { spawnSync } from 'node:child_process';
import { lstatSync, readdirSync, realpathSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, isAbsolute, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { destination, host, readDevelopmentConfig } from './dev-target.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const maxBuffer = 128 * 1024 * 1024;

function command(program, args, options = {}) {
    const result = spawnSync(program, args, { cwd: root, maxBuffer, ...options });
    if (result.error || result.status !== 0) {
        throw new Error(`${program} failed: ${result.error?.message || result.stderr?.toString().trim() || `exit ${result.status}`}`);
    }
    return result.stdout;
}

function gitPaths(args) {
    return command('git', args).toString('utf8').split('\0').filter(Boolean);
}

// Rules from the existing SFTP configuration, plus conservative secret exclusions.
function exclusion(path, extraRules) {
    const lower = path.toLowerCase();
    const parts = lower.split('/');
    const name = parts.at(-1);
    if (parts.some(part => ['.git', '.vscode', '.ssh', '.aws', 'vendor', 'node_modules', 'playwright-report', 'test-results'].includes(part)) ||
        parts.some(part => part === '.env' || part.startsWith('.env.')) ||
        parts.some(part => ['credentials', 'secrets'].includes(part)) ||
        /(^|\/)(?:auth\.json|\.npmrc|\.netrc|\.pypirc|credentials(?:\.[^/]*)?|(?:access[_-]?)?token(?:\.[^/]*)?|id_(?:rsa|dsa|ecdsa|ed25519)(?:\..*)?)$/.test(lower) ||
        /\.(?:pem|key|p12|pfx|sqlite(?:3)?(?:[-.][^/]*)?|db(?:[-.][^/]*)?|log(?:\.[^/]*)?)$/.test(name) ||
        lower === 'public/build' || lower.startsWith('public/build/') ||
        lower === 'storage/logs' || lower.startsWith('storage/logs/')) return 'safety rule';
    if (extraRules.some(rule => matchesRule(path, rule))) return 'SFTP ignore';
    return null;
}

function matchesRule(path, rule) {
    if (typeof rule !== 'string' || !rule) return false;
    const pattern = rule.replace(/^\/+|\/+$/g, '');
    let regex = '';
    for (let i = 0; i < pattern.length; i++) {
        const char = pattern[i];
        if (char === '*') {
            if (pattern[i + 1] === '*') { regex += '.*'; i++; }
            else regex += '[^/]*';
        } else if (char === '?') regex += '[^/]';
        else regex += char.replace(/[\\^$.*+?()[\]{}|]/g, '\\$&');
    }
    return new RegExp(`^${regex}(?:/|$)`, 'i').test(path);
}

function safeFile(path) {
    if (!path || isAbsolute(path) || path.includes('\\') || /[\x00-\x1f\x7f:]/.test(path) ||
        path.split('/').some(part => !part || part === '.' || part === '..')) return 'invalid path';
    const realRoot = realpathSync(root);
    let current = root;
    const parts = path.split('/');
    for (let i = 0; i < parts.length; i++) {
        current = join(current, parts[i]);
        let stat;
        try { stat = lstatSync(current); } catch (error) {
            if (error.code === 'ENOENT') return 'deleted';
            throw error;
        }
        if (stat.isSymbolicLink()) return 'symbolic link';
        if (i < parts.length - 1 && !stat.isDirectory()) return 'invalid parent';
        if (i === parts.length - 1 && !stat.isFile()) return 'not a regular file';
    }
    const rel = relative(realRoot, realpathSync(current));
    if (!rel || rel === '..' || rel.startsWith(`..${sep}`) || isAbsolute(rel)) return 'outside repository';
    return null;
}

function untrackedPaths(rules) {
    const result = [];
    function visit(path) {
        path = path.replace(/\/$/, '');
        if (!path) return;
        const ignored = spawnSync('git', ['check-ignore', '-q', '--no-index', '--', path], { cwd: root });
        if (ignored.error || (ignored.status !== 0 && ignored.status !== 1)) throw new Error(`git check-ignore failed: ${ignored.error?.message || ignored.stderr?.toString()}`);
        if (ignored.status === 0) return;
        // Never enumerate through a link, including Windows directory junctions.
        const info = lstatSync(join(root, ...path.split('/')));
        if (info.isSymbolicLink() || !info.isDirectory() || exclusion(path, rules)) { result.push(path); return; }
        for (const name of readdirSync(join(root, ...path.split('/')))) visit(`${path}/${name}`);
    }
    for (const path of gitPaths(['ls-files', '--others', '--exclude-standard', '--directory', '-z'])) visit(path);
    return result;
}

// Only regular files are accepted; each destination parent is opened without
// following symlinks. Temporary files are atomically renamed into place.
const remoteScript = `import base64, os, secrets, stat, sys, tarfile, tempfile
root = '${destination}'
if os.path.realpath(root) != root:
    raise RuntimeError('development directory contains a symlink')
with tempfile.TemporaryFile() as archive:
    while True:
        chunk = sys.stdin.buffer.read(1024 * 1024)
        if not chunk: break
        archive.write(chunk)
    archive.seek(0)
    with tarfile.open(fileobj=archive, mode='r:*') as tar:
        members = tar.getmembers()
        seen = set()
        for member in members:
            name = member.name.removeprefix('./')
            parts = name.split('/')
            if not member.isfile() or name in seen or any(p in ('', '.', '..') for p in parts) or chr(92) in name or ':' in name:
                raise RuntimeError('unsafe archive member: ' + repr(member.name))
            seen.add(name)
        rootfd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            for member in members:
                parts = member.name.removeprefix('./').split('/')
                fd = os.dup(rootfd)
                temp = None
                try:
                    for part in parts[:-1]:
                        try: os.mkdir(part, 0o755, dir_fd=fd)
                        except FileExistsError: pass
                        nextfd = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
                        os.close(fd)
                        fd = nextfd
                    try:
                        existing = os.stat(parts[-1], dir_fd=fd, follow_symlinks=False)
                        if not stat.S_ISREG(existing.st_mode): raise RuntimeError('unsafe destination: ' + member.name)
                    except FileNotFoundError: pass
                    temp = '.dev-sync-' + secrets.token_hex(16)
                    outfd = os.open(temp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600, dir_fd=fd)
                    with os.fdopen(outfd, 'wb') as out, tar.extractfile(member) as source:
                        while True:
                            chunk = source.read(1024 * 1024)
                            if not chunk: break
                            out.write(chunk)
                        os.fchmod(out.fileno(), member.mode & 0o777)
                    os.replace(temp, parts[-1], src_dir_fd=fd, dst_dir_fd=fd)
                    temp = None
                    print('uploaded: ' + member.name, flush=True)
                finally:
                    if temp:
                        try: os.unlink(temp, dir_fd=fd)
                        except FileNotFoundError: pass
                    os.close(fd)
        finally:
            os.close(rootfd)
`;

function main() {
    const args = process.argv.slice(2);
    if (args.some(arg => arg !== '--dry-run') || args.length > 1) throw new Error('Usage: node scripts/dev-sync.mjs [--dry-run]');
    const dryRun = args.includes('--dry-run');
    const gitRoot = command('git', ['rev-parse', '--show-toplevel']).toString().trim();
    if (realpathSync(gitRoot) !== realpathSync(root)) throw new Error('Script must reside in the repository root/scripts directory');
    const rules = readDevelopmentConfig(root).ignore;
    const paths = new Set([
        ...gitPaths(['diff', '--name-only', '--no-renames', '-z', '--']),
        ...gitPaths(['diff', '--cached', '--name-only', '--no-renames', '-z', '--']),
        ...untrackedPaths(rules),
    ]);
    const files = [], excluded = [], deleted = [];
    for (const path of [...paths].sort()) {
        const reason = exclusion(path, rules);
        if (reason) { excluded.push([path, reason]); continue; }
        const safety = safeFile(path);
        if (safety === 'deleted') deleted.push(path);
        else if (safety) excluded.push([path, safety]);
        else files.push(path);
    }
    console.log(`[TARGET] ${host}:${destination}/${dryRun ? ' (dry run)' : ''}`);
    for (const path of files) console.log(`[UPLOAD] ${path}`);
    for (const [path, reason] of excluded) console.log(`[EXCLUDE] ${path} (${reason})`);
    for (const path of deleted) console.log(`[DELETED: no remote deletion] ${path}`);
    if (!files.length) { console.log('[OK] No files to upload.'); return; }
    if (dryRun) { console.log(`[OK] Dry run: ${files.length} file(s); no server connection.`); return; }

    // Abort if the configuration changed while the file list was prepared.
    if (JSON.stringify(readDevelopmentConfig(root).ignore) !== JSON.stringify(rules)) throw new Error('SFTP configuration changed during sync');
    const key = process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy');
    const encoded = Buffer.from(remoteScript, 'utf8').toString('base64');
    const remote = `python3 -c "exec(__import__('base64').b64decode('${encoded}'))"`;
    // Windows bsdtar reads UTF-8 list files using the active code page. Passing
    // Unicode arguments directly works there; batches stay below its command limit.
    const batches = [];
    let batch = [], length = 0;
    for (const path of files) {
        const size = path.length * 2 + 8; // Conservative allowance for Windows quoting.
        if (size > 20000) throw new Error(`Path is too long: ${path}`);
        if (length + size > 20000) { batches.push(batch); batch = []; length = 0; }
        batch.push(`./${path}`);
        length += size;
    }
    if (batch.length) batches.push(batch);
    for (const [index, names] of batches.entries()) {
        if (JSON.stringify(readDevelopmentConfig(root).ignore) !== JSON.stringify(rules)) throw new Error('SFTP configuration changed during sync');
        // Recheck immediately before tar opens the files.
        for (const name of names) {
            const problem = safeFile(name.slice(2));
            if (problem) throw new Error(`File changed before packaging: ${name} (${problem})`);
        }
        let archive;
        try { archive = command('tar', ['-cf', '-', '--', ...names]); }
        catch (error) { throw new Error(`Packaging failed; previous batches may have been uploaded: ${error.message}`); }
        if (JSON.stringify(readDevelopmentConfig(root).ignore) !== JSON.stringify(rules)) throw new Error('SFTP configuration changed during sync');
        console.log(`[TRANSFER] batch ${index + 1}/${batches.length}`);
        const result = spawnSync('ssh', ['-i', key, '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', host, remote], { input: archive, stdio: ['pipe', 'inherit', 'inherit'] });
        if (result.error || result.status !== 0) throw new Error(`SSH upload failed; some files may already have been uploaded: ${result.error?.message || `exit ${result.status}`}`);
    }
    console.log(`[OK] Uploaded ${files.length} file(s) to the development server.`);
}

try { main(); } catch (error) { console.error(`[FAIL] ${error.message}`); process.exitCode = 1; }
