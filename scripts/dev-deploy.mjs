import { watch, readFileSync, readdirSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { homedir } from 'node:os';
import { join } from 'node:path';

const host = 'canghun13@ssh-canghun13.alwaysdata.net';
const remote = '/home/canghun13/finance-insight-dev/public/build';
const key = process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy');

const sshOptions = [
    '-i', key,
    '-o', 'IdentitiesOnly=yes',
    '-o', 'BatchMode=yes',
    '-o', 'StrictHostKeyChecking=yes',
];

let deployedHash = '';
let timer;

function deploy() {
    const start = Date.now();

    console.log('\n[BUILD] 빌드 시작');

    const build = spawnSync(process.execPath, [
        'node_modules/vite/bin/vite.js', 'build',
    ], { stdio: 'inherit' });

    if (build.status !== 0) {
        console.error('[FAIL] 빌드 실패');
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
        return;
    }

    const command = [
        'set -e',
        `cd ${remote}`,
        'tmp=$(mktemp -d .deploy-XXXXXX)',
        'trap \'rm -rf "$tmp"\' EXIT',
        'tar -xf - -C "$tmp"',
        'mkdir -p assets',
        'cp -an "$tmp/assets/." assets/',
        'mv "$tmp/fonts-manifest.json" fonts-manifest.json',
        'mv "$tmp/manifest.json" manifest.json',
    ].join(' && ');

    const upload = spawnSync('ssh', [
        ...sshOptions, host, command,
    ], {
        input: archive.stdout,
        stdio: ['pipe', 'inherit', 'inherit'],
    });

    if (upload.status !== 0) {
        console.error('[FAIL] 업로드 실패');
        return;
    }

    deployedHash = currentHash;

    console.log(
        `[SUCCESS] 개발 서버 배포 완료 (${((Date.now() - start) / 1000).toFixed(1)}초)`
    );
}

watch('resources', { recursive: true }, () => {
    clearTimeout(timer);
    timer = setTimeout(deploy, 700);
});

console.log('[WATCH] 프론트엔드 변경 감지 시작');

deploy();