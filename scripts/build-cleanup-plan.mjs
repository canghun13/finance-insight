import { lstatSync, readFileSync, realpathSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { snapshot } from './build-inventory.mjs';
import { readDeploymentHistory } from './build-history-reader.mjs';
import { classifyRetention } from './build-retention.mjs';

/** Read-only policy plan. Deletion requires an independent locked revalidation. */
export function plan(project, now = Date.now()) {
    project = resolve(project);
    if (realpathSync(project) !== project) throw new Error('Unsafe project path');
    const root = join(project, 'storage/app/private');
    if (realpathSync(root) !== root) throw new Error('Unsafe private storage');
    const observationsPath = join(root, 'build-asset-observations.json');
    const stat = lstatSync(observationsPath);
    if (!stat.isFile() || stat.isSymbolicLink() || stat.nlink !== 1) throw new Error('Unsafe observations');
    const observations = JSON.parse(readFileSync(observationsPath, 'utf8'));
    if (observations?.version !== 1 || !Array.isArray(observations.items)) throw new Error('Invalid observations');
    const history = readDeploymentHistory(join(root, 'build-history'));
    if (!history.length) throw new Error('No committed deployment history');
    history.sort((a, b) => Date.parse(b.after.observed_at) - Date.parse(a.after.observed_at));
    const build = join(project, 'public/build');
    const current = snapshot(build, new Date(now));
    if (history[0].after.manifest_sha256 !== current.manifest_sha256 || history[0].after.fonts_manifest_sha256 !== current.fonts_manifest_sha256) throw new Error('Current manifest is not the latest committed deployment');
    if (history[0].after.history_integrity === 'verified' && JSON.stringify(history[0].after.recovery) !== JSON.stringify(current.recovery)) throw new Error('Current recovery evidence differs from deployment history');
    const deployments = history.map(entry => {
        const refs = new Map();
        for (const item of [...entry.before.referenced, ...entry.after.referenced]) {
            if (refs.has(item.file) && refs.get(item.file).sha256 !== item.sha256) throw new Error('Conflicting deployment hashes');
            refs.set(item.file, item);
        }
        return { ...entry.after, referenced: [...refs.values()] };
    });
    const threshold = Date.parse(deployments[Math.min(2, deployments.length - 1)].observed_at);
    for (const deployment of deployments) {
        const time = Date.parse(deployment.observed_at);
        if (time < threshold && now - time >= 90 * 86400000) continue;
        for (const item of deployment.referenced) {
            const path = join(build, item.file), info = lstatSync(path);
            if (!info.isFile() || info.isSymbolicLink() || info.nlink !== 1 || realpathSync(path) !== path || createHash('sha256').update(readFileSync(path)).digest('hex') !== item.sha256) throw new Error('Protected deployment asset mismatch');
        }
    }
    const decisions = classifyRetention(current, deployments, observations.items, now);
    const sizes = new Map(current.unclassified.map(item => [item.file, item.bytes]));
    return { current_manifest_sha256: current.manifest_sha256, current_fonts_manifest_sha256: current.fonts_manifest_sha256, decisions: decisions.map(item => ({ ...item, bytes: sizes.get(item.file) })), protected: current.referenced, history_count: history.length, recovery: current.recovery };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        if (process.argv.length !== 3) throw new Error('Usage: build-cleanup-plan.mjs PROJECT');
        console.log(JSON.stringify(plan(process.argv[2])));
    } catch (error) { console.error('[FAIL] ' + error.message); process.exitCode = 1; }
}
