export type ScreenerFilters = Record<string, string>;
export const screenerFields = [
    ['revenue', '매출액', '원'], ['operating', '영업이익', '원'], ['profit', '당기순이익', '원'],
    ['roe', 'ROE', '%'], ['roa', 'ROA', '%'], ['net_margin', '순이익률', '%'], ['debt_ratio', '부채비율', '%'], ['current_ratio', '유동비율', '%'],
    ['revenue_growth', '매출액 증가율', '%'], ['operating_growth', '영업이익 증가율', '%'], ['profit_growth', '당기순이익 증가율', '%'],
] as const;
export function defaults(): ScreenerFilters { return { year: '2025', scope: 'CFS', q: '', sort: 'corp_name', direction: 'asc', page: '1' }; }
export function readFilters(url: URL): ScreenerFilters {
    const result = defaults();
    for (const key of [...Object.keys(result), ...screenerFields.flatMap(([name]) => [`${name}_min`, `${name}_max`])]) {
        const value = url.searchParams.get(`screen_${key}`);
        if (value !== null) result[key] = value;
    }
    if (!/^\d{4}$/.test(result.year ?? '') || Number(result.year) < 2015 || Number(result.year) > new Date().getFullYear()) result.year = '2025';
    if (!['CFS', 'OFS'].includes(result.scope ?? '')) result.scope = 'CFS';
    if (!['corp_name', 'stock_code', ...screenerFields.map(f => f[0])].includes(result.sort ?? '')) result.sort = 'corp_name';
    if (!['asc', 'desc'].includes(result.direction ?? '')) result.direction = 'asc';
    if (!/^\d+$/.test(result.page ?? '') || Number(result.page) < 1 || Number(result.page) > 100000) result.page = '1';
    return result;
}
export function saveFilters(url: URL, filters: ScreenerFilters): URL {
    const next = new URL(url);
    for (const key of [...next.searchParams.keys()]) if (key.startsWith('screen_')) next.searchParams.delete(key);
    for (const [key, value] of Object.entries(filters)) if (value !== '') next.searchParams.set(`screen_${key}`, value);
    return next;
}
export function requestUrl(base: string, filters: ScreenerFilters): URL {
    const url = new URL('api/financial-screener', base);
    for (const [key, value] of Object.entries(filters)) if (value !== '') url.searchParams.set(key, value);
    return url;
}
export function displayScaled(value: string | null, ratio: boolean): string {
    if (value === null || !/^-?\d+$/.test(value)) return '—';
    const negative = value.startsWith('-'); const digits = BigInt(value); const abs = digits < 0n ? -digits : digits;
    if (!ratio) return `${negative ? '-' : ''}${abs.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',')}`;
    return `${negative ? '-' : ''}${abs / 100n}.${String(abs % 100n).padStart(2, '0')}%`;
}
export function createLoader(update: (value: { loading: boolean; data: any; error: boolean }) => void) {
    let sequence = 0; let controller: AbortController | undefined;
    function cancel() { sequence++; controller?.abort(); }
    async function load(url: URL, request: typeof fetch = fetch) {
        cancel(); const current = sequence; controller = new AbortController(); update({ loading: true, data: null, error: false });
        try { const result = await request(url, { signal: controller.signal, headers: { Accept: 'application/json' } }); if (!result.ok) throw new Error(); const data = await result.json(); if (current === sequence) update({ loading: false, data, error: false }); }
        catch { if (current === sequence) update({ loading: false, data: null, error: true }); }
    }
    return { cancel, load };
}
