import { formatMetricAmount, operatingMargin, selectMetric, type MetricRow } from './financialMetrics';

export type TrendYear = { year: number; data: MetricRow[] | null; meta: { fetched_at: string; stale: boolean }; error?: { code: string } };
export type TrendPoint = { year: number; revenue: number | null; operating: number | null; profit: number | null; margin: number | null; revenueText: string; operatingText: string; profitText: string; marginText: string; revenueRaw: string | null; operatingRaw: string | null; profitRaw: string | null; omittedCurrency: boolean };

// Chart coordinates are approximate, in 억원. Exact original strings are used
// in tooltips and the accessible table, never floating-point arithmetic.
function amount(row: MetricRow | undefined): { value: number | null; text: string } {
    if (!row || row.currency?.trim() !== 'KRW' || row.thstrm_amount === null) return { value: null, text: '—' };
    const text = formatMetricAmount(row.thstrm_amount, row.currency);
    const value = Number(row.thstrm_amount.replaceAll(',', '')) / 100000000;
    return { value: text !== '—' && Number.isFinite(value) ? value : null, text };
}

export function buildTrendPoints(years: TrendYear[]): TrendPoint[] {
    return years.map(({ year, data }) => {
        const rows = data ?? [];
        const revenueRow = selectMetric(rows, 'revenue', false);
        const operatingRow = selectMetric(rows, 'operating', false);
        const profitRow = selectMetric(rows, 'profit', false);
        const revenue = amount(revenueRow), operating = amount(operatingRow), profit = amount(profitRow);
        const marginText = operatingMargin(revenueRow, operatingRow, false);
        const marginNumber = marginText === '—' ? NaN : Number(marginText.slice(0, -1));
        return { year, revenue: revenue.value, operating: operating.value, profit: profit.value, margin: Number.isFinite(marginNumber) ? marginNumber : null,
            revenueText: revenue.text, operatingText: operating.text, profitText: profit.text, marginText,
            revenueRaw: revenue.value === null ? null : revenueRow?.thstrm_amount ?? null, operatingRaw: operating.value === null ? null : operatingRow?.thstrm_amount ?? null, profitRaw: profit.value === null ? null : profitRow?.thstrm_amount ?? null,
            omittedCurrency: [revenueRow, operatingRow, profitRow].some(row => !!row && row.currency?.trim() !== 'KRW') };
    });
}
