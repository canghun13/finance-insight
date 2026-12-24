import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

let source = await readFile(new URL('../../resources/js/admin.ts', import.meta.url), 'utf8');
source = source.replace("import { AuthError, errorMessage } from './auth';", "class AuthError extends Error { constructor(status, message, errors) { super(message); this.status = status; this.errors = errors; } } const errorMessage = () => 'error';");
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { adminUrl, adminRequest } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('admin URLs preserve deployment prefix and encode filters', () => {
    const url = adminUrl('https://example.test/dev/', 'users', { search: 'A & B', status: 'active', page: '2', empty: '' });
    assert.equal(url.pathname, '/dev/api/admin/users');
    assert.equal(url.searchParams.get('search'), 'A & B');
    assert.equal(url.searchParams.get('page'), '2');
    assert.equal(url.searchParams.has('empty'), false);
});

test('status updates send CSRF and do not retry on failure', async () => {
    let calls = 0;
    await assert.rejects(adminRequest('https://example.test/dev/', 'users/5/status', 'token', {}, { suspended: true, reason: 'reason' }, async (url, options) => {
        calls++;
        assert.equal(url.pathname, '/dev/api/admin/users/5/status');
        assert.equal(options.method, 'PATCH');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'token');
        assert.equal(options.credentials, 'same-origin');
        return new Response('{}', { status: 403 });
    }), error => error.status === 403);
    assert.equal(calls, 1);
});

test('status validation explains a conflicting account state', async () => {
    await assert.rejects(adminRequest('https://example.test/dev/', 'users/5/status', 'token', {}, { suspended: true }, async () =>
        new Response(JSON.stringify({ errors: { suspended: ['이미 해당 상태입니다.'] } }), { status: 422 })
    ), error => error.status === 422 && error.message === '이미 해당 상태입니다.');
});
