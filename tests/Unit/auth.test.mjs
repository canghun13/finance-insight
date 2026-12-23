import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import ts from 'typescript';

const source = await readFile(new URL('../../resources/js/auth.ts', import.meta.url), 'utf8');
const code = ts.transpileModule(source, { compilerOptions: { target: ts.ScriptTarget.ES2022, module: ts.ModuleKind.ESNext } }).outputText;
const { authUrl, createAuthClient, AuthError, errorMessage } = await import(`data:text/javascript;base64,${Buffer.from(code).toString('base64')}`);

test('authentication URLs preserve the deployment prefix', () => {
    for (const path of ['finance-insight', 'finance-insight-dev']) {
        assert.equal(authUrl(`https://example.test/${path}/`, 'login').pathname, `/${path}/api/login`);
    }
});

test('guest session lookup is a same-origin GET and does not use a CSRF request header', async () => {
    const client = createAuthClient('https://example.test/sub/', () => 'token', () => {}, async (url, options) => {
        assert.equal(url.pathname, '/sub/api/session');
        assert.equal(options.method, 'GET');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.headers['X-CSRF-TOKEN'], undefined);
        return new Response(JSON.stringify({ user: null }));
    });
    assert.equal((await client('session')).user, null);
});

test('POST requests use and replace the CSRF token without relying on a shared cookie', async () => {
    let token = 'before';
    const client = createAuthClient('https://example.test/sub/', () => token, value => { token = value; }, async (url, options) => {
        assert.equal(url.pathname, '/sub/api/login');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'before');
        assert.equal(options.credentials, 'same-origin');
        return new Response(JSON.stringify({ user: { id: 1 }, csrf_token: 'after' }), { status: 200 });
    });
    await client('login', { email: 'test@example.com', password: 'secret' });
    assert.equal(token, 'after');
});

test('registration and logout refresh the token for the next request', async () => {
    let token = 'initial';
    const tokens = ['registered', 'logged-out'];
    const client = createAuthClient('https://example.test/sub/', () => token, value => { token = value; }, async (_url, options) => {
        assert.equal(options.headers['X-CSRF-TOKEN'], token);
        return new Response(JSON.stringify({ csrf_token: tokens.shift() }));
    });
    await client('register', {});
    assert.equal(token, 'registered');
    await client('logout');
    assert.equal(token, 'logged-out');
});

test('errors are mapped and a CSRF failure never retries a POST', async () => {
    for (const status of [401, 419, 422, 429, 500]) {
        let count = 0;
        const client = createAuthClient('https://example.test/sub/', () => 'token', () => {}, async () => { count++; return new Response(JSON.stringify({ errors: { email: ['invalid'] } }), { status }); });
        await assert.rejects(client('login', {}), error => error instanceof AuthError && error.status === status && error.message === errorMessage(status) && error.errors.email[0] === 'invalid');
        assert.equal(count, 1);
    }
});

test('network errors and stale token responses are handled', async () => {
    const failed = createAuthClient('https://example.test/', () => '', () => {}, async () => { throw new Error('network'); });
    await assert.rejects(failed('me'), error => error instanceof AuthError && error.status === 0);
    let token = 'current';
    const stale = createAuthClient('https://example.test/', () => token, value => { token = value; }, async () => new Response(JSON.stringify({ csrf_token: 'stale' })));
    await stale('me', undefined, () => false);
    assert.equal(token, 'current');
});
