import { lstatSync, readFileSync, readdirSync, realpathSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { join, resolve } from 'node:path';

const sha256 = data => createHash('sha256').update(data).digest('hex');
const hashPattern = /^[a-f0-9]{64}$/;

function safeFile(path) {
    const info = lstatSync(path);
    if (!info.isFile() || info.isSymbolicLink() || info.nlink !== 1) throw new Error('Unsafe history file');
    return JSON.parse(readFileSync(path, 'utf8'));
}

function validate(record) {
    if (!record || record.version !== 1 || !Array.isArray(record.referenced) || typeof record.observed_at !== 'string'
        || !hashPattern.test(record.manifest_sha256 || '') || !hashPattern.test(record.fonts_manifest_sha256 || '')) throw new Error('Invalid history record');
    for (const item of record.referenced) {
        if (!item || typeof item.file !== 'string' || !/^assets\/[A-Za-z0-9_.-]+$/.test(item.file) || item.file.includes('..') || !hashPattern.test(item.sha256 || '')) throw new Error('Invalid history reference');
    }
    const rawManifest = record.manifest_raw_base64;
    const rawFonts = record.fonts_manifest_raw_base64;
    const legacy = rawManifest === undefined && rawFonts === undefined;
    if (!legacy) {
        if (typeof rawManifest !== 'string' || typeof rawFonts !== 'string') throw new Error('Incomplete raw manifests');
        for (const [raw, expected, parsed] of [[rawManifest, record.manifest_sha256, record.manifest], [rawFonts, record.fonts_manifest_sha256, record.fonts_manifest]]) {
            const bytes = Buffer.from(raw, 'base64');
            if (bytes.toString('base64') !== raw || sha256(bytes) !== expected || JSON.stringify(JSON.parse(bytes.toString('utf8'))) !== JSON.stringify(parsed)) throw new Error('History manifest mismatch');
        }
    }
    const refs = new Map(record.referenced.map(item => [item.file, item.sha256]));
    if (refs.size !== record.referenced.length || !record.manifest || typeof record.manifest !== 'object' || Array.isArray(record.manifest) || !Object.keys(record.manifest).length) throw new Error('Invalid historical manifest');
    for (const item of Object.values(record.manifest)) {
        if (!item || typeof item !== 'object' || !refs.has(item.file)) throw new Error('Missing historical reference');
        for (const key of ['css', 'assets']) {
            if (item[key] !== undefined && !Array.isArray(item[key])) throw new Error('Invalid historical references');
            for (const name of item[key] || []) if (!refs.has(name)) throw new Error('Missing historical reference');
        }
        for (const key of ['imports', 'dynamicImports']) {
            if (item[key] !== undefined && !Array.isArray(item[key])) throw new Error('Invalid historical imports');
            for (const name of item[key] || []) if (!Object.hasOwn(record.manifest, name)) throw new Error('Missing historical import');
        }
    }
    function validateFontReferences(value) {
        if (typeof value === 'string') {
            for (const match of value.matchAll(/(?:\/build\/|\.\/)?assets\/[A-Za-z0-9_.-]+/g)) {
                if (!refs.has(match[0].replace(/^\/build\/|^\.\//, ''))) throw new Error('Missing historical font');
            }
        } else if (Array.isArray(value)) value.forEach(validateFontReferences);
        else if (value && typeof value === 'object') Object.values(value).forEach(validateFontReferences);
    }
    validateFontReferences(record.fonts_manifest);
    if (legacy) return { ...record, recovery: { status: 'unknown' }, history_integrity: 'legacy' };
    if (record.recovery?.status === 'verified') {
        const proof = record.recovery, manifest = record.manifest;
        if (proof.version !== 1 || !hashPattern.test(proof.metadata_sha256 || '') || manifest?.['resources/js/app.ts']?.file !== proof.entry) throw new Error('Invalid recovery evidence');
        if (refs.get(proof.entry) !== proof.entry_sha256 || refs.get(proof.file) !== proof.sha256 || !hashPattern.test(proof.sha256 || '')) throw new Error('Recovery evidence mismatch');
        const queue = ['resources/js/app.ts'], seen = new Set();
        while (queue.length) {
            const key = queue.pop();
            if (seen.has(key)) continue;
            seen.add(key);
            const item = manifest[key];
            if (!item || (item.imports !== undefined && !Array.isArray(item.imports)) || (item.dynamicImports !== undefined && !Array.isArray(item.dynamicImports))) throw new Error('Invalid recovery imports');
            queue.push(...(item.imports || []), ...(item.dynamicImports || []));
        }
        if (![...seen].some(key => manifest[key].file === proof.file)) throw new Error('Unreachable recovery evidence');
    } else if (record.recovery?.status !== 'unknown') throw new Error('Invalid recovery status');
    return { ...record, history_integrity: 'verified' };
}

/** Read only committed records. Incomplete deployments block cleanup. */
export function readDeploymentHistory(root) {
    root = resolve(root);
    if (realpathSync(root) !== root || !lstatSync(root).isDirectory()) throw new Error('Unsafe history directory');
    const result = [];
    for (const name of readdirSync(root)) {
        if (/^pending-[a-f0-9]{32}$/.test(name)) throw new Error('Unresolved pending deployment');
        if (!/^committed-[a-f0-9]{32}$/.test(name)) throw new Error('Unknown history entry');
        const dir = join(root, name), info = lstatSync(dir);
        if (!info.isDirectory() || info.isSymbolicLink() || realpathSync(dir) !== dir) throw new Error('Unsafe history entry');
        const before = validate(safeFile(join(dir, 'before.json')));
        const incoming = validate(safeFile(join(dir, 'incoming.json')));
        const after = validate(safeFile(join(dir, 'after.json')));
        if (incoming.manifest_sha256 !== after.manifest_sha256 || incoming.fonts_manifest_sha256 !== after.fonts_manifest_sha256
            || JSON.stringify(incoming.referenced) !== JSON.stringify(after.referenced)
            || JSON.stringify(incoming.recovery) !== JSON.stringify(after.recovery)) throw new Error('Inconsistent committed history');
        result.push({ id: name, before, incoming, after });
    }
    return result;
}
