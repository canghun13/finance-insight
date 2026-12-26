import { createHash } from 'node:crypto';

const digest = text => createHash('sha256').update(text).digest('hex');
const normalize = value => value.replaceAll('\\', '/');

// This proof is derived from Rollup's rendered module graph and final chunk
// bytes, rather than the presence of the source file or a configuration flag.
export function recoveryEvidence() {
    return {
        name: 'finance-insight-recovery-evidence',
        apply: 'build',
        generateBundle(_options, bundle) {
            const chunks = Object.values(bundle).filter(item => item.type === 'chunk');
            const entry = chunks.find(chunk => chunk.isEntry && normalize(chunk.facadeModuleId || '').endsWith('/resources/js/app.ts'));
            if (!entry) this.error('Application entry chunk missing');
            const recovery = chunks.filter(chunk => Object.entries(chunk.modules).some(([id, info]) => normalize(id).endsWith('/resources/js/buildRecovery.ts') && info.renderedLength > 0));
            if (recovery.length !== 1 || !recovery[0].code.includes('data-build-recovery-version')) this.error('Rendered recovery module missing');
            const byName = new Map(chunks.map(chunk => [chunk.fileName, chunk]));
            const seen = new Set(), queue = [entry.fileName];
            while (queue.length) {
                const name = queue.pop();
                if (seen.has(name)) continue;
                seen.add(name);
                const chunk = byName.get(name);
                if (chunk) queue.push(...chunk.imports, ...chunk.dynamicImports);
            }
            if (!seen.has(recovery[0].fileName)) this.error('Recovery module is not reachable from the application entry');
            this.emitFile({ type: 'asset', fileName: 'build-capabilities.json', source: JSON.stringify({ version: 1, recovery: { version: 1, entry: entry.fileName, entry_sha256: digest(entry.code), file: recovery[0].fileName, sha256: digest(recovery[0].code) } }) });
        },
    };
}
