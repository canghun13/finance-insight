import { test } from 'node:test';
import assert from 'node:assert/strict';
import { recoveryEvidence } from './vite-recovery-evidence.mjs';

test('requires rendered recovery code reachable from the app entry', () => {
    const emitted = [];
    const context = { error(message) { throw new Error(message); }, emitFile(file) { emitted.push(file); } };
    const entry = { type: 'chunk', isEntry: true, facadeModuleId: '/p/resources/js/app.ts', fileName: 'assets/app.js', modules: {}, code: 'app', imports: [], dynamicImports: [] };
    const recovery = { type: 'chunk', isEntry: false, fileName: 'assets/recovery.js', modules: { '/p/resources/js/buildRecovery.ts': { renderedLength: 25 } }, code: 'data-build-recovery-version', imports: [], dynamicImports: [] };
    const generate = recoveryEvidence().generateBundle.bind(context);
    assert.throws(() => generate({}, { entry }), /recovery module missing/i);
    assert.throws(() => generate({}, { entry, recovery }), /not reachable/i);
    entry.dynamicImports = ['assets/recovery.js'];
    generate({}, { entry, recovery });
    const proof = JSON.parse(emitted[0].source);
    assert.equal(proof.recovery.entry, 'assets/app.js');
    assert.equal(proof.recovery.file, 'assets/recovery.js');
    assert.match(proof.recovery.sha256, /^[a-f0-9]{64}$/);
});
