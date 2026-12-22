import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/auth.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { createAuthClient, AuthError } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('account changes use the correct URL, method, session and CSRF token', async () => {
    let token = 'initial';
    const calls = [];
    const client = createAuthClient('https://example.test/dev/', () => token, value => { token = value; }, async (url, options) => {
        calls.push({ path: url.pathname, method: options.method, token: options.headers['X-CSRF-TOKEN'], credentials: options.credentials, body: JSON.parse(options.body) });
        return new Response(JSON.stringify({ csrf_token: 'rotated' }));
    });
    await client('account', { name: 'Name', email: 'a@example.com' });
    await client('account/password', { current_password: 'old', password: 'new' });
    await client('account/delete', { current_password: 'old', confirmation: '탈퇴' });
    assert.deepEqual(calls.map(c => [c.path, c.method]), [['/dev/api/account', 'PATCH'], ['/dev/api/account/password', 'PUT'], ['/dev/api/account', 'DELETE']]);
    assert.deepEqual(calls.map(c => c.token), ['initial', 'rotated', 'rotated']);
    assert.ok(calls.every(c => c.credentials === 'same-origin'));
    assert.equal(calls[2].body.confirmation, '탈퇴');
});

test('account errors expose validation messages and never retry destructive requests', async () => {
    let calls = 0;
    const client = createAuthClient('https://example.test/', () => 'token', () => {}, async () => {
        calls++;
        return new Response(JSON.stringify({ errors: { current_password: ['incorrect'] } }), { status: 422 });
    });
    await assert.rejects(client('account/delete', { current_password: 'bad' }), error => error instanceof AuthError && error.status === 422 && error.errors.current_password[0] === 'incorrect');
    assert.equal(calls, 1);
});

test('an expired session can rotate the CSRF token before another login', async () => {
    let token = 'old';
    const client = createAuthClient('https://example.test/', () => token, value => { token = value; }, async () =>
        new Response(JSON.stringify({ csrf_token: 'new' }), { status: 401 }));
    await assert.rejects(client('account', {}), error => error instanceof AuthError && error.status === 401);
    assert.equal(token, 'new');
});
