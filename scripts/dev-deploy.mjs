import { watch, readFileSync, readdirSync, realpathSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { homedir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { destination, host, readDevelopmentConfig } from './dev-target.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const remote = `${destination}/public/build`;
const key = process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy');

const sshOptions = [
    '-i', key,
    '-o', 'IdentitiesOnly=yes',
    '-o', 'BatchMode=yes',
    '-o', 'StrictHostKeyChecking=yes',
];

let deployedHash = '';
let timer;
let watcher;

function checkTarget() {
    try { readDevelopmentConfig(root); return true; }
    catch (error) {
        console.error(`[FAIL] ${error.message}`);
        watcher?.close();
        clearTimeout(timer);
        process.exitCode = 1;
        return false;
    }
}

function deploy() {
    if (!checkTarget()) return;
    const start = Date.now();

    console.log('\n[BUILD] 빌드 시작');

    const build = spawnSync(process.execPath, [
        'node_modules/vite/bin/vite.js', 'build',
    ], { stdio: 'inherit' });

    if (build.status !== 0) {
        console.error('[FAIL] 빌드 실패');
        process.exitCode = 1;
        return;
    }

    const files = [
        ...readdirSync('public/build/assets')
            .sort()
            .map(file => `assets/${file}`),
        'fonts-manifest.json',
        'manifest.json',
    ];

    const hash = createHash('sha256');

    for (const file of files) {
        hash.update(file);
        hash.update(readFileSync(`public/build/${file}`));
    }

    const currentHash = hash.digest('hex');

    if (currentHash === deployedHash) {
        console.log('[SKIP] 변경사항 없음');
        return;
    }

    const archive = spawnSync('tar', [
        '-cf', '-', '-C', 'public/build',
        'assets', 'fonts-manifest.json', 'manifest.json',
    ], { maxBuffer: 64 * 1024 * 1024 });

    if (archive.status !== 0) {
        console.error('[FAIL] 빌드 파일 패키징 실패');
        process.exitCode = 1;
        return;
    }

    const command = [
        'set -e',
        `cd ${remote}`,
        `test "$(pwd -P)" = '${remote}'`,
        'tmp=$(mktemp -d .deploy-XXXXXX)',
        'trap \'rm -rf "$tmp"\' EXIT',
        'tar -xf - -C "$tmp"',
        'test ! -L assets',
        'mkdir -p assets',
        'test -z "$(find assets -type l -print -quit)"',
        'cp -an "$tmp/assets/." assets/',
        'mv "$tmp/fonts-manifest.json" fonts-manifest.json',
        'mv "$tmp/manifest.json" manifest.json',
    ].join(' && ');

    if (!checkTarget()) return;
    const upload = spawnSync('ssh', [
        ...sshOptions, host, command,
    ], {
        input: archive.stdout,
        stdio: ['pipe', 'inherit', 'inherit'],
    });

    if (upload.status !== 0) {
        console.error('[FAIL] 업로드 실패');
        process.exitCode = 1;
        return;
    }

    deployedHash = currentHash;

    console.log(
        `[SUCCESS] 개발 서버 배포 완료 (${((Date.now() - start) / 1000).toFixed(1)}초)`
    );
}

try {
    const args = process.argv.slice(2);
    if (args.some(arg => !['--dry-run', '--once'].includes(arg)) || args.length > 1) throw new Error('Usage: node scripts/dev-deploy.mjs [--dry-run|--once]');
    if (realpathSync(process.cwd()) !== realpathSync(root)) throw new Error('Run from the repository root');
    readDevelopmentConfig(root);
    console.log(`[TARGET] ${host}:${remote}${args.includes('--dry-run') ? ' (dry run)' : ''}`);
    if (args.includes('--dry-run')) {
        console.log('[OK] Dry run: no build or server connection.');
    } else if (args.includes('--once')) {
        deploy();
    } else {
        watcher = watch('resources', { recursive: true }, () => {
            clearTimeout(timer);
            timer = setTimeout(deploy, 700);
        });
        console.log('[WATCH] 프론트엔드 변경 감지 시작');
        deploy();
    }
} catch (error) { console.error(`[FAIL] ${error.message}`); process.exitCode = 1; }
