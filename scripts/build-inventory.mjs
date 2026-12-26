import { existsSync, lstatSync, readFileSync, readdirSync, realpathSync } from 'node:fs';
import { isAbsolute, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';

// Read-only inventory. Old files have no deployment history, so none is
// classified as safe to remove merely because it is absent from the manifest.
export function inventory(build) {
    build = resolve(build);
    if (realpathSync(build) !== build || !lstatSync(build).isDirectory()) throw new Error('Unsafe build directory');
    function file(name) {
        if (typeof name !== 'string' || isAbsolute(name) || name.includes('\\') || !name.startsWith('assets/') || name.split('/').some(p => !p || p === '.' || p === '..')) throw new Error('Unsafe asset path');
        let current = build;
        for (const part of name.split('/')) {
            current = join(current, part);
            if (lstatSync(current).isSymbolicLink()) throw new Error('Asset symlink');
        }
        const info = lstatSync(current);
        if (!realpathSync(current).startsWith(build + sep) || !info.isFile() || info.nlink !== 1) throw new Error('Missing or unsafe asset');
        return current;
    }
    function json(name) {
        const path = join(build, name);
        const info = lstatSync(path);
        if (info.isSymbolicLink() || !info.isFile() || info.nlink !== 1) throw new Error('Unsafe manifest');
        return JSON.parse(readFileSync(path, 'utf8'));
    }
    const manifest = json('manifest.json');
    if (!manifest || Array.isArray(manifest) || typeof manifest !== 'object' || !Object.keys(manifest).length) throw new Error('Invalid manifest');
    const protectedFiles = new Set();
    const add = name => { file(name); protectedFiles.add(name); };
    for (const entry of Object.values(manifest)) {
        if (!entry || typeof entry !== 'object' || Array.isArray(entry)) throw new Error('Invalid manifest entry');
        add(entry.file);
        for (const key of ['css', 'assets']) {
            if (entry[key] !== undefined && !Array.isArray(entry[key])) throw new Error('Invalid asset references');
            for (const name of entry[key] || []) add(name);
        }
        for (const key of ['imports', 'dynamicImports']) {
            if (entry[key] !== undefined && !Array.isArray(entry[key])) throw new Error('Invalid imports');
            for (const name of entry[key] || []) if (typeof name !== 'string' || !Object.hasOwn(manifest, name)) throw new Error('Missing import');
        }
    }
    const fonts = json('fonts-manifest.json');
    if (!fonts || typeof fonts !== 'object' || Array.isArray(fonts)) throw new Error('Invalid fonts manifest');
    function visit(value) {
        if (typeof value === 'string') {
            for (const match of value.matchAll(/(?:\/build\/|\.\/)?assets\/[A-Za-z0-9_.-]+/g)) add(match[0].replace(/^\/build\/|^\.\//, ''));
        } else if (Array.isArray(value)) value.forEach(visit);
        else if (value && typeof value === 'object') Object.values(value).forEach(visit);
    }
    visit(fonts);
    // Inspect explicit asset URLs in CSS and JS; ambiguous/computed URLs do not
    // make any other file eligible for deletion.
    for (const name of protectedFiles) {
        if (/\.(css|js)$/.test(name)) visit(readFileSync(file(name), 'utf8'));
    }
    const assets = join(build, 'assets');
    if (lstatSync(assets).isSymbolicLink() || !lstatSync(assets).isDirectory()) throw new Error('Unsafe assets directory');
    const unknown = [];
    for (const entry of readdirSync(assets, { withFileTypes: true })) {
        if (!entry.isFile() || entry.isSymbolicLink()) throw new Error('Unsafe assets entry');
        const name = 'assets/' + entry.name;
        const path = file(name);
        if (!protectedFiles.has(name)) unknown.push({ file: name, bytes: lstatSync(path).size });
    }
    return { protected: [...protectedFiles].sort(), unclassified: unknown.sort((a, b) => a.file.localeCompare(b.file)), deletable: [], reclaimable_bytes: 0 };
}

// Capture immutable evidence for a future deployment-history writer. This does
// not establish a retention deadline or authorize deletion of unknown files.
export function snapshot(build, observedAt = new Date()) {
    const root = resolve(build);
    const result = inventory(root);
    if (!(observedAt instanceof Date) || !Number.isFinite(observedAt.getTime())) throw new Error('Invalid observation time');
    const hash = path => createHash('sha256').update(readFileSync(path)).digest('hex');
    const files = names => names.map(name => ({ file: name, sha256: hash(join(root, name)) }));
    const capabilityPath = join(root, 'build-capabilities.json');
    let recovery = { status: 'unknown' };
    if (existsSync(capabilityPath) || (() => { try { lstatSync(capabilityPath); return true; } catch (e) { if (e.code === 'ENOENT') return false; throw e; } })()) {
        const info = lstatSync(capabilityPath);
        if (!info.isFile() || info.isSymbolicLink() || info.nlink !== 1) throw new Error('Unsafe capability metadata');
        const metadata = JSON.parse(readFileSync(capabilityPath, 'utf8'));
        const proof = metadata?.recovery;
        const manifest = JSON.parse(readFileSync(join(root, 'manifest.json'), 'utf8'));
        const app = manifest['resources/js/app.ts'];
        if (metadata?.version !== 1 || proof?.version !== 1 || !app || app.file !== proof.entry || !result.protected.includes(proof.file)
            || !/^[a-f0-9]{64}$/.test(proof.entry_sha256 || '') || !/^[a-f0-9]{64}$/.test(proof.sha256 || '')) throw new Error('Invalid recovery evidence');
        const reachable = new Set(), pending = ['resources/js/app.ts'];
        while (pending.length) {
            const key = pending.pop();
            if (reachable.has(key)) continue;
            reachable.add(key);
            const item = manifest[key];
            if (!item) throw new Error('Missing recovery import');
            pending.push(...(item.imports || []), ...(item.dynamicImports || []));
        }
        if (![...reachable].some(key => manifest[key].file === proof.file)
            || hash(join(root, proof.entry)) !== proof.entry_sha256 || hash(join(root, proof.file)) !== proof.sha256
            || !readFileSync(join(root, proof.file), 'utf8').includes('data-build-recovery-version')) throw new Error('Recovery evidence mismatch');
        recovery = { status: 'verified', version: 1, entry: proof.entry, entry_sha256: proof.entry_sha256, file: proof.file, sha256: proof.sha256, metadata_sha256: hash(capabilityPath) };
    }
    return {
        version: 1,
        observed_at: observedAt.toISOString(),
        manifest_sha256: hash(join(root, 'manifest.json')),
        fonts_manifest_sha256: hash(join(root, 'fonts-manifest.json')),
        recovery,
        referenced: files(result.protected),
        unclassified: result.unclassified.map(entry => ({ ...entry, sha256: hash(join(root, entry.file)) })),
    };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        if (process.argv.length !== 3 && !(process.argv.length === 4 && process.argv[3] === '--snapshot')) throw new Error('Usage: node scripts/build-inventory.mjs BUILD_DIRECTORY [--snapshot]');
        console.log(JSON.stringify(process.argv[3] === '--snapshot' ? snapshot(process.argv[2]) : inventory(process.argv[2]), null, 2));
    } catch (error) { console.error('[FAIL] ' + error.message); process.exitCode = 1; }
}
