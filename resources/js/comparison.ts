import type { Company } from './company';
import { selectMetric, type MetricRow } from './financialMetrics';
import { buildTrendPoints, type TrendPoint, type TrendYear } from './financialTrends';

export const metricKeys = ['revenue', 'operating', 'profit', 'margin'] as const;
export type MetricKey = typeof metricKeys[number];
export const metricLabels: Record<MetricKey, string> = { revenue: '매출액', operating: '영업이익', profit: '당기순이익', margin: '영업이익률' };
export const colors = ['#315c89', '#429591', '#b1774d'];
export function addCompany(selected: Company[], company: Company): Company[] {
    return selected.length >= 3 || selected.some(item => item.corp_code === company.corp_code) ? selected : [...selected, company];
}
export function removeCompany(selected: Company[], code: string): Company[] {
    return selected.filter(company => company.corp_code !== code);
}
export function canCompare(selected: Company[]): boolean { return selected.length >= 2 && selected.length <= 3 && new Set(selected.map(c => c.corp_code)).size === selected.length; }

// Comparison excludes foreign/unknown currencies from both amounts and ratios.
export function comparisonPoints(years: TrendYear[]): TrendPoint[] {
    const points = buildTrendPoints(years);
    return points.map((point, index) => {
        const rows = years[index]?.data ?? [];
        const revenue = selectMetric(rows, 'revenue', false), operating = selectMetric(rows, 'operating', false);
        return revenue?.currency?.trim() === 'KRW' && operating?.currency?.trim() === 'KRW' ? point : { ...point, margin: null, marginText: '—' };
    });
}
export function annualPoint(year: number, rows: MetricRow[] | null, meta: TrendYear['meta']): TrendPoint {
    return comparisonPoints([{ year, data: rows, meta }])[0]!;
}
export function hasValues(point: TrendPoint): boolean { return metricKeys.some(key => point[key] !== null); }

export type LoadState<T> = { status: 'pending' | 'loading' | 'success' | 'empty' | 'error'; data?: T; stale?: boolean };
export type Loaded<T> = { data: T; empty: boolean; stale: boolean };

// A generation guards state even if a fetch implementation ignores abort.
export function createSequentialLoader<T>(update: (code: string, state: LoadState<T>) => void) {
    let generation = 0;
    let controller: AbortController | undefined;
    function cancel() { generation++; controller?.abort(); controller = undefined; }
    async function run(companies: Company[], load: (company: Company, signal: AbortSignal) => Promise<Loaded<T>>) {
        cancel();
        const current = generation;
        const active = new AbortController();
        controller = active;
        for (const company of companies) update(company.corp_code, { status: 'pending' });
        for (const company of companies) {
            if (current !== generation) return;
            update(company.corp_code, { status: 'loading' });
            try {
                const result = await load(company, active.signal);
                if (current !== generation) return;
                update(company.corp_code, { status: result.empty ? 'empty' : 'success', data: result.data, stale: result.stale });
            } catch {
                if (current !== generation) return;
                update(company.corp_code, { status: 'error' });
            }
        }
        if (current === generation) controller = undefined;
    }
    return { run, cancel };
}
