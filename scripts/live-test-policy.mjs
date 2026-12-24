// The HTTP allowlist is deliberately independent of editable deployment config.
export const liveOrigin = 'https://canghun13.alwaysdata.net';
export const livePrefix = '/finance-insight-dev/';

export function allowedLiveRequest(rawUrl, method, adminTargets = new Set()) {
    let url;
    try { url = new URL(rawUrl); } catch { return false; }
    if (url.origin !== liveOrigin || !url.pathname.startsWith(livePrefix) || /%(?:2f|5c|2e)/i.test(url.pathname)) return false;
    const path = url.pathname.slice(livePrefix.length);
    if (/^api\/(?:disclosures|watchlist-disclosures)(?:\/|$)/.test(path) ||
        /^api\/companies\/[0-9]{8}(?:\/(?:financial-statements|financial-trends))?$/.test(path)) return false;
    if (['GET', 'HEAD'].includes(method)) return true;
    const fixed = new Map([
        ['api/register', ['POST']], ['api/login', ['POST']], ['api/logout', ['POST']], ['api/account', ['PATCH', 'DELETE']],
        ['api/watchlist-groups', ['POST']], ['api/watchlist/bulk', ['POST']],
        ['api/screener-presets', ['POST']], ['api/comparison-presets', ['POST']],
    ]);
    if (fixed.get(path)?.includes(method)) return true;
    if (/^api\/watchlist\/[0-9]{8}$/.test(path)) return ['POST', 'DELETE'].includes(method);
    if (/^api\/watchlist\/[0-9]{8}\/group$/.test(path)) return method === 'PATCH';
    if (/^api\/watchlist-groups\/[1-9][0-9]*$/.test(path)) return ['PATCH', 'DELETE'].includes(method);
    if (/^api\/(?:screener-presets|comparison-presets)\/[1-9][0-9]*$/.test(path)) return ['PUT', 'DELETE'].includes(method);
    const admin = /^api\/admin\/users\/([1-9][0-9]*)(?:\/(status|role))?$/.exec(path);
    return !!admin && adminTargets.has(Number(admin[1])) && (method === 'PATCH' || (method === 'DELETE' && !admin[2]));
}
