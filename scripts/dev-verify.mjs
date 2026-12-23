import { spawnSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync, readdirSync, realpathSync, rmdirSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { destination, host, readDevelopmentConfig } from './dev-target.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const names = ['js', 'types', 'build', 'sync', 'laravel', 'e2e'];
export function plan(args) {
    if (new Set(args).size !== args.length || args.some(a => !['--dry-run', '--apply', '--full'].includes(a) && !a.startsWith('--checks='))) throw new Error('Invalid arguments');
    const checks = args.filter(a => a.startsWith('--checks='));
    if (checks.length > 1 || (checks.length && args.includes('--full'))) throw new Error('Choose --full or --checks');
    const selected = checks.length ? checks[0].slice(9).split(',') : args.includes('--full') ? names.filter(n => n !== 'sync' || args.includes('--apply')) : ['js', 'types'];
    if (!selected.length || new Set(selected).size !== selected.length || selected.some(s => !names.includes(s))) throw new Error('Invalid checks');
    if (selected.includes('sync') && !args.includes('--apply') && !args.includes('--dry-run')) throw new Error('Sync requires --apply');
    if (args.includes('--apply') && !selected.includes('sync') && !selected.includes('build')) throw new Error('--apply requires sync or build');
    return { selected: names.filter(n => selected.includes(n)), dry: args.includes('--dry-run'), apply: args.includes('--apply') };
}

export function execute(steps, run) {
    const results = [];
    for (const step of steps) {
        const start = Date.now();
        const result = run(step);
        results.push({ step, code: result.status ?? 1, ms: Date.now() - start });
        if (result.status !== 0) { if (result.stdout) process.stderr.write(result.stdout); if (result.stderr) process.stderr.write(result.stderr); break; }
    }
    return results;
}

function main() {
    const options = plan(process.argv.slice(2));
    if (realpathSync(process.cwd()) !== realpathSync(root)) throw new Error('Run from repository root');
    const config = readDevelopmentConfig(root);
    console.log(`[TARGET] ${host}:${destination}`);
    if (config.uploadOnSave) console.log('[NOTICE] SFTP uploadOnSave is enabled; concurrent editor uploads can change server files during verification.');
    const syncPreview = spawnSync(process.execPath, ['scripts/dev-sync.mjs', '--dry-run'], { cwd: root, encoding: 'utf8' });
    if (syncPreview.status !== 0) throw new Error(syncPreview.stderr || 'Sync preview failed');
    process.stdout.write(syncPreview.stdout);
    console.log('[NOTICE] Sync transfers only local changes relative to HEAD; remote checkout equivalence is not verified.');
    console.log(`[PLAN] ${options.selected.join(' -> ')}; apply=${options.apply}; dry-run=${options.dry}`);
    if (options.dry) return;
    const lock = join(root, 'storage', 'framework', 'cache', 'dev-verify.lock');
    try { mkdirSync(lock); } catch { throw new Error('Verification lock exists or cannot be created'); }
    try {
        const key = process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy');
        const ssh = ['-i', key, '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', host];
        const fileHash = path => createHash('sha256').update(readFileSync(join(root, path))).digest('hex');
        const results = execute(options.selected, step => {
            let program = process.execPath, args;
            if (step === 'js') args = ['--test', ...readdirSync(join(root, 'tests/Unit')).filter(f => f.endsWith('.test.mjs')).map(f => `tests/Unit/${f}`)];
            if (step === 'types') args = ['node_modules/vue-tsc/bin/vue-tsc.js', '--noEmit'];
            if (step === 'build') args = options.apply ? ['scripts/dev-deploy.mjs', '--once'] : ['node_modules/vite/bin/vite.js', 'build'];
            if (step === 'sync') args = ['scripts/dev-sync.mjs'];
            if (step === 'e2e') args = ['node_modules/@playwright/test/cli.js', 'test', '--workers=1'];
            if (step === 'laravel') {
                program = 'ssh';
                const suffix = randomBytes(12).toString('hex');
                const guard = ['tests/TestCase.php', 'phpunit.xml'].map(p => `test "$(sha256sum ${p} | cut -d ' ' -f1)" = '${fileHash(p)}'`).join(' && ');
                args = [...ssh, `cd ${destination} && test "$(pwd -P)" = '${destination}' && ${guard} && APP_URL=http://localhost APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: DB_URL= CACHE_STORE=array SESSION_DRIVER=array APP_CONFIG_CACHE=/tmp/finance-insight-test-${suffix}.php php artisan test`];
            }
            console.log(`[RUN] ${step}`);
            return spawnSync(program, args, { cwd: root, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
        });
        for (const result of results) console.log(`[RESULT] ${result.step}: exit ${result.code}, ${result.ms}ms`);
        if (results.some(r => r.code !== 0)) { console.error('[STOP] Later steps were not run; sync or deployment may be partial.'); process.exitCode = 1; }
    } finally { rmdirSync(lock); }
}
if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try { main(); } catch (error) { console.error(`[FAIL] ${error.message}`); process.exitCode = 1; }
}
