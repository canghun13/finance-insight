import { test } from 'node:test';
import assert from 'node:assert/strict';
import { plan, execute } from './dev-verify.mjs';
import { selectDevelopmentConfig } from './dev-target.mjs';

test('dry run, selections and ordered full plan', () => {
    assert.deepEqual(plan(['--checks=types,js', '--dry-run']).selected, ['js', 'types']);
    assert.equal(plan(['--full', '--dry-run']).dry, true);
    assert.deepEqual(plan(['--full', '--apply']).selected, ['js', 'types', 'build', 'sync', 'laravel', 'e2e']);
    assert.throws(() => plan(['--checks=sync']));
    assert.throws(() => plan(['--checks=bogus']));
    assert.throws(() => plan(['--full', '--checks=js']));
});

test('stops at failure without executing later steps', () => {
    const calls = [];
    const results = execute(['js', 'types', 'build'], step => { calls.push(step); return { status: step === 'types' ? 2 : 0 }; });
    assert.deepEqual(calls, ['js', 'types']);
    assert.equal(results.at(-1).code, 2);
});

test('production-only configuration is rejected', () => {
    assert.throws(() => selectDevelopmentConfig({ protocol: 'sftp', host: 'ssh-canghun13.alwaysdata.net', username: 'canghun13', remotePath: '/home/canghun13/finance-insight', ignore: [] }));
});
