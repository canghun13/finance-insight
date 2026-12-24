import assert from 'node:assert/strict';
import { test } from 'node:test';
import { allowedLiveRequest as allowed } from '../../scripts/live-test-policy.mjs';

const base = 'https://canghun13.alwaysdata.net/finance-insight-dev/';
test('실제 테스트는 개발 경로와 명시된 본인 계정 변경만 허용한다', () => {
    assert.equal(allowed(base + 'api/register', 'POST'), true);
    assert.equal(allowed(base + 'api/screener-presets/42', 'PUT'), true);
    assert.equal(allowed(base + 'api/watchlist/00126380', 'DELETE'), true);
    assert.equal(allowed(base + 'api/admin/users/8/status', 'PATCH'), false);
    assert.equal(allowed(base + 'api/admin/users/8/status', 'PATCH', new Set([8])), true);
    assert.equal(allowed(base + 'api/admin/users/9/status', 'PATCH', new Set([8])), false);
    assert.equal(allowed(base + 'api/admin/users/8', 'DELETE', new Set([8])), true);
    assert.equal(allowed(base + 'api/admin/users/9', 'DELETE', new Set([8])), false);
    assert.equal(allowed(base + 'api/admin/users/8/role', 'PATCH', new Set([8])), true);
    assert.equal(allowed(base + 'api/admin/users/9/role', 'PATCH', new Set([8])), false);
    assert.equal(allowed(base + 'api/admin/users/8/status', 'DELETE', new Set([8])), false);
    assert.equal(allowed(base.replace('finance-insight-dev/', 'finance-insight/') + 'api/register', 'POST'), false);
    assert.equal(allowed('https://other.example/finance-insight-dev/api/register', 'POST'), false);
    assert.equal(allowed(base + '%2f..%2ffinance-insight/api/register', 'GET'), false);
    assert.equal(allowed(base + 'api/disclosures', 'GET'), false);
    assert.equal(allowed(base + 'api/companies/00126380/financial-statements', 'GET'), false);
    assert.equal(allowed(base + 'api/companies/00126380/quarterly-trends', 'GET'), true);
    assert.equal(allowed(base + 'api/admin/users/08/status', 'PATCH', new Set([8])), false);
});
