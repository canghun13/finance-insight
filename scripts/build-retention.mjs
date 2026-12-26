const DAY = 24 * 60 * 60 * 1000;
const validHash = value => typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);
const validName = value => typeof value === 'string' && /^assets\/[A-Za-z0-9_.-]+$/.test(value) && !value.includes('..');

function timestamp(value, now) {
    const n = Date.parse(value);
    if (!Number.isFinite(n) || n > now) throw new Error('Invalid observation timestamp');
    return n;
}

function references(record, now) {
    if (!record || !Array.isArray(record.referenced)) throw new Error('Invalid deployment references');
    timestamp(record.observed_at, now);
    const names = new Map();
    for (const entry of record.referenced) {
        if (!entry || !validName(entry.file) || !validHash(entry.sha256) || names.has(entry.file)) throw new Error('Invalid deployment asset');
        names.set(entry.file, entry.sha256);
    }
    return names;
}

// Pure policy engine: the caller must validate manifests, history integrity,
// first-observation persistence and locks before using this result for deletion.
export function classifyRetention(current, deployments, observations, now = Date.now()) {
    if (!Number.isFinite(now) || !Array.isArray(deployments) || !Array.isArray(observations) || !current || !Array.isArray(current.unclassified)) throw new Error('Invalid retention input');
    const active = references(current, now);
    const records = deployments.map(record => ({ record, time: timestamp(record.observed_at, now), refs: references(record, now) })).sort((a, b) => b.time - a.time);
    const protectedNames = new Set(active.keys());
    const thirdLatest = records[Math.min(2, records.length - 1)]?.time;
    for (const deployment of records) {
        if (deployment.time >= thirdLatest || now - deployment.time < 90 * DAY) for (const name of deployment.refs.keys()) protectedNames.add(name);
    }
    // A later legacy/unknown deployment breaks the verified transition period.
    // The current build must also have independent recovery evidence.
    let transition = null;
    if (current.recovery?.status === 'verified' && current.recovery?.version === 1) {
        for (const item of records) {
            if (item.record.recovery?.status !== 'verified' || item.record.recovery?.version !== 1) break;
            transition = item.time;
        }
    }
    const first = new Map();
    for (const item of observations) {
        if (!item || !validName(item.file) || !validHash(item.sha256)) throw new Error('Invalid initial observation');
        const time = timestamp(item.observed_at, now);
        const existing = first.get(item.file);
        if (!existing || time < existing.time) first.set(item.file, { time, sha256: item.sha256 });
        else if (time === existing.time && item.sha256 !== existing.sha256) throw new Error('Conflicting observations');
    }
    const decisions = [];
    const seen = new Set();
    for (const item of current.unclassified) {
        if (!item || !validName(item.file) || !validHash(item.sha256) || seen.has(item.file)) throw new Error('Invalid current asset');
        seen.add(item.file);
        const observed = first.get(item.file);
        let reason = 'eligible';
        if (protectedNames.has(item.file)) reason = 'protected_deployment';
        else if (!observed) reason = 'not_observed';
        else if (observed.sha256 !== item.sha256) reason = 'hash_changed';
        else if (now - observed.time < 90 * DAY) reason = 'observation_period';
        else if (transition === null || now - transition < 90 * DAY) reason = 'recovery_transition';
        decisions.push({ file: item.file, sha256: item.sha256, reason });
    }
    return decisions;
}
