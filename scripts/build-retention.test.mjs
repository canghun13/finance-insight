import { test } from 'node:test';
import assert from 'node:assert/strict';
import { classifyRetention } from './build-retention.mjs';

const now = Date.parse('2028-01-01T00:00:00Z');
const date = days => new Date(now - days * 86400000).toISOString();
const sha = 'a'.repeat(64);
const file = name => ({ file: 'assets/' + name + '.js', sha256: sha });
const deployment = (days, name, verified = true) => ({ observed_at: date(days), referenced: [file(name)], recovery: { status: verified ? 'verified' : 'unknown', version: 1 } });

test('requires observation and recovery transition while protecting recent and 90-day deployments', () => {
    const current = { observed_at: date(0), referenced: [file('current')], recovery: { status: 'verified', version: 1 }, unclassified: ['eligible', 'recent', 'young', 'unknown', 'changed'].map(file) };
    const history = [deployment(1, 'recent'), deployment(2, 'two'), deployment(3, 'three'), deployment(89, 'young'), deployment(180, 'four')];
    const observations = ['eligible', 'recent', 'young', 'changed'].map(name => ({ ...file(name), observed_at: date(100) }));
    observations.find(x => x.file.includes('changed')).sha256 = 'b'.repeat(64);
    const result = classifyRetention(current, history, observations, now);
    assert.deepEqual(result.map(x => x.reason), ['eligible', 'protected_deployment', 'protected_deployment', 'not_observed', 'hash_changed']);
    assert.equal(classifyRetention(current, [deployment(1, 'recent')], observations, now)[0].reason, 'recovery_transition');
    assert.equal(classifyRetention(current, [deployment(1, 'recent'), deployment(5, 'old', false), deployment(180, 'earlier')], observations, now)[0].reason, 'recovery_transition');
});

test('rejects traversal, malformed hashes and future timestamps', () => {
    const current = { observed_at: date(0), referenced: [], unclassified: [{ file: 'assets/../secret', sha256: sha }] };
    assert.throws(() => classifyRetention(current, [], [], now));
    current.unclassified = [{ file: 'assets/a.js', sha256: 'bad' }];
    assert.throws(() => classifyRetention(current, [], [], now));
    current.unclassified = [];
    current.observed_at = date(-1);
    assert.throws(() => classifyRetention(current, [], [], now));
});
