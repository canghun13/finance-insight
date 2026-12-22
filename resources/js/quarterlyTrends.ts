export type Basis = 'quarter' | 'cumulative';
export type QuarterPoint = {
    year: number; quarter: number; report: string; status: 'available' | 'not_collected' | 'period_unverified' | 'incomplete' | 'calculation_unavailable';
    currency?: string | null; scope?: string; source?: string; complete?: boolean;
    period?: { quarter_start: string; cumulative_start: string; end: string } | null;
    amounts?: Record<Basis, Record<string, string | null>>;
    ratios_scaled_100?: Record<string, Record<string, string | null>>;
};
export type QuarterResponse = { data: QuarterPoint[] };
export const definitions = [
    ['revenue', '매출액', 'amount'], ['operating', '영업이익', 'amount'], ['profit', '당기순이익', 'amount'],
    ['revenue_growth', '매출액 증가율', 'ratio'], ['operating_growth', '영업이익 증가율', 'ratio'], ['profit_growth', '순이익 증가율', 'ratio'],
    ['operating_margin', '영업이익률', 'ratio'], ['net_margin', '순이익률', 'ratio'],
    ['roe', 'ROE · 누적', 'ratio'], ['roa', 'ROA · 누적', 'ratio'], ['debt_ratio', '부채비율 · 분기 말', 'ratio'], ['current_ratio', '유동비율 · 분기 말', 'ratio'],
] as const;
export type Metric = typeof definitions[number][0];
export function exactAmount(value: string | null | undefined): string {
    if (value == null || !/^-?\d+(?:\.\d+)?$/.test(value)) return '—';
    const [whole = '', fraction] = value.split('.');
    return whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (fraction === undefined ? '' : '.' + fraction);
}
export function exactRatio(value: string | null | undefined): string {
    if (value == null || !/^-?\d+$/.test(value)) return '—';
    const n = BigInt(value); const negative = n < 0n; const absolute = negative ? -n : n;
    return `${negative ? '-' : ''}${absolute / 100n}.${String(absolute % 100n).padStart(2, '0')}%`;
}
export function metric(point: QuarterPoint | undefined, basis: Basis, key: Metric): string | null {
    if (!point || point.status === 'not_collected') return null;
    if (key === 'revenue' || key === 'operating' || key === 'profit') return point.amounts?.[basis]?.[key] ?? null;
    if ((key === 'roe' || key === 'roa') && basis === 'quarter') return null;
    const bucket = key === 'debt_ratio' || key === 'current_ratio' ? 'balance' : key === 'roe' || key === 'roa' ? 'cumulative' : basis;
    return point.ratios_scaled_100?.[bucket]?.[key] ?? null;
}
export function periodKey(point: QuarterPoint | undefined, basis: Basis): string | null {
    if (!point?.period || point.status === 'period_unverified') return null;
    const start = basis === 'quarter' ? point.period.quarter_start : point.period.cumulative_start;
    return start && point.period.end ? `${start} ~ ${point.period.end}` : null;
}
export function comparable(points: (QuarterPoint | undefined)[], basis: Basis, amount: boolean): boolean {
    if (points.length < 2 || points.some(p => !p || p.status !== 'available' || !periodKey(p, basis))) return false;
    if (!points.every(p => periodKey(p, basis) === periodKey(points[0], basis))) return false;
    return !amount || (!!points[0]?.currency && points.every(p => p?.currency === points[0]?.currency));
}
export function usable(point: QuarterPoint | undefined, basis: Basis, key: Metric): boolean {
    return !!point && point.status !== 'not_collected' && point.status !== 'period_unverified'
        && !!periodKey(point, basis) && metric(point, basis, key) !== null;
}
export function comparableForMetric(points: (QuarterPoint | undefined)[], basis: Basis, key: Metric, amount: boolean): boolean {
    const present = points.filter((p): p is QuarterPoint => usable(p, basis, key));
    if (!present.length) return false;
    if (!present.every(p => periodKey(p, basis) === periodKey(present[0], basis))) return false;
    return !amount || (!!present[0]?.currency && present.every(p => p.currency === present[0]?.currency));
}
export function createQuarterLoader(update: (code: string, data: QuarterPoint[] | null) => void) {
    let generation = 0;
    let controller: AbortController | undefined;
    function cancel() { generation++; controller?.abort(); controller = undefined; }
    async function run(base: string, codes: string[], scope: string, request: typeof fetch = fetch, endYear?: string) {
        cancel(); const current = generation; const active = new AbortController(); controller = active;
        for (const code of codes) {
            try {
                const url = new URL(`api/companies/${encodeURIComponent(code)}/quarterly-trends`, base);
                url.searchParams.set('scope', scope);
                if (endYear) url.searchParams.set('end_year', endYear);
                const response = await request(url, { signal: active.signal, headers: { Accept: 'application/json' } });
                if (!response.ok) throw new Error('request');
                const data = await response.json() as QuarterResponse;
                if (current !== generation) return;
                update(code, data.data);
            } catch {
                if (current !== generation) return;
                update(code, null);
            }
        }
    }
    return { run, cancel };
}
