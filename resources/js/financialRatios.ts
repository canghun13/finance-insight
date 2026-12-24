import { selectMetric, type MetricRow } from './financialMetrics';

export type RatioRow = MetricRow;
export type AnnualResult = { data: RatioRow[] | null; meta: { fetched_at: string; stale: boolean } };
export type AnnualYear = { year: number; status: 'ok' | 'empty' | 'error'; data: RatioRow[] | null; stale: boolean };
export type RatioKey = 'roe' | 'roa' | 'netMargin' | 'debtRatio' | 'currentRatio' | 'revenueGrowth' | 'operatingGrowth' | 'profitGrowth';
export type RatioPoint = { year: number; values: Record<RatioKey, string>; status: AnnualYear['status']; stale: boolean };

const balanceDefinitions = {
    assets: { ids: ['ifrs-full_Assets'], names: ['자산총계'] },
    equity: { ids: ['ifrs-full_Equity'], names: ['자본총계'] },
    liabilities: { ids: ['ifrs-full_Liabilities'], names: ['부채총계'] },
    currentAssets: { ids: ['ifrs-full_CurrentAssets'], names: ['유동자산'] },
    currentLiabilities: { ids: ['ifrs-full_CurrentLiabilities'], names: ['유동부채'] },
} as const;
type BalanceKey = keyof typeof balanceDefinitions;
type Amount = { n: bigint; d: bigint; currency: string };

function parseAmount(row: MetricRow | undefined): Amount | null {
    const text = row?.thstrm_amount?.trim();
    const currency = row?.currency?.trim();
    if (!text || !currency || !/^-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?$/.test(text)) return null;
    const normalized = text.replaceAll(',', '');
    const [whole, fraction = ''] = normalized.split('.');
    if (!whole || whole.length + fraction.length > 100 || fraction.length > 30) return null;
    return { n: BigInt(whole + fraction), d: 10n ** BigInt(fraction.length), currency };
}

function selectBalance(rows: MetricRow[], key: BalanceKey): MetricRow | undefined {
    const definition = balanceDefinitions[key];
    const eligible = rows.filter(row => row.sj_div === 'BS' && (row.account_detail === null || ['', '-'].includes(row.account_detail.trim())));
    const standard = eligible.filter(row => row.account_id !== null && (definition.ids as readonly string[]).includes(row.account_id));
    const named = eligible.filter(row => (row.account_id === null || row.account_id.trim() === '' || /^-\s*표준계정코드\s*미사용\s*-$/.test(row.account_id.trim())) && (definition.names as readonly string[]).includes(row.account_nm.trim()));
    const candidates = standard.length ? [...standard, ...named] : named;
    // Multiple BS matches are ambiguous even if the amounts happen to agree.
    return candidates.length === 1 ? candidates[0] : undefined;
}

function percentage(n: bigint, d: bigint): string {
    if (d <= 0n) return '—';
    const negative = n < 0n;
    const abs = negative ? -n : n;
    const scaled = (abs * 10000n * 2n + d) / (2n * d);
    return `${negative && scaled !== 0n ? '-' : ''}${scaled / 100n}.${String(scaled % 100n).padStart(2, '0')}%`;
}
function ratio(numerator: Amount | null, denominator: Amount | null): string {
    if (!numerator || !denominator || numerator.currency !== denominator.currency || denominator.n <= 0n) return '—';
    return percentage(numerator.n * denominator.d, numerator.d * denominator.n);
}
function averageRatio(profit: Amount | null, current: Amount | null, previous: Amount | null): string {
    if (!profit || !current || !previous || profit.currency !== current.currency || current.currency !== previous.currency) return '—';
    const sum = current.n * previous.d + previous.n * current.d;
    if (sum <= 0n) return '—';
    return percentage(profit.n * 2n * current.d * previous.d, profit.d * sum);
}
function growth(current: Amount | null, previous: Amount | null): string {
    if (!current || !previous || current.currency !== previous.currency || previous.n <= 0n) return '—';
    return percentage(current.n * previous.d - previous.n * current.d, current.d * previous.n);
}

export function calculateRatios(years: AnnualYear[], endYear: number): RatioPoint[] {
    const byYear = new Map(years.map(year => [year.year, year]));
    const amount = (year: number, key: BalanceKey | 'revenue' | 'operating' | 'profit') => {
        const entry = byYear.get(year);
        if (entry?.status !== 'ok') return null;
        const rows = entry.data ?? [];
        return parseAmount(key in balanceDefinitions ? selectBalance(rows, key as BalanceKey) : selectMetric(rows, key as 'revenue' | 'operating' | 'profit', false));
    };
    return Array.from({ length: 5 }, (_, i) => endYear - 4 + i).filter(year => year >= 2015).map(year => {
        const current = byYear.get(year);
        const previous = byYear.get(year - 1);
        const profit = amount(year, 'profit');
        return { year, status: current?.status ?? 'empty', stale: !!current?.stale || !!previous?.stale, values: {
            roe: averageRatio(profit, amount(year, 'equity'), amount(year - 1, 'equity')),
            roa: averageRatio(profit, amount(year, 'assets'), amount(year - 1, 'assets')),
            netMargin: ratio(profit, amount(year, 'revenue')),
            debtRatio: ratio(amount(year, 'liabilities'), amount(year, 'equity')),
            currentRatio: ratio(amount(year, 'currentAssets'), amount(year, 'currentLiabilities')),
            revenueGrowth: growth(amount(year, 'revenue'), amount(year - 1, 'revenue')),
            operatingGrowth: growth(amount(year, 'operating'), amount(year - 1, 'operating')),
            profitGrowth: growth(profit, amount(year - 1, 'profit')),
        } };
    });
}

export function createAnnualLoader(update: (state: { loading: boolean; years: AnnualYear[] }) => void) {
    let generation = 0;
    let controller: AbortController | undefined;
    function cancel() { generation++; controller?.abort(); controller = undefined; }
    async function load(base: string, corpCode: string, endYear: number, scope: string, selected: AnnualResult | null, request: typeof fetch = fetch, shared: AnnualYear[] = []) {
        cancel(); const current = generation; const abort = new AbortController(); controller = abort;
        const years: AnnualYear[] = [];
        const sharedByYear = new Map(shared.map(item => [item.year, item]));
        let stopped = shared.some(item => item.status === 'error');
        update({ loading: true, years: [] });
        for (let year = Math.max(2015, endYear - 5); year <= endYear; year++) {
            if (current !== generation) return;
            const cached = sharedByYear.get(year);
            if (cached) { years.push(cached); continue; }
            if (stopped && !(year === endYear && selected)) { years.push({ year, status: 'error', data: null, stale: false }); continue; }
            try {
                let result = year === endYear ? selected : null;
                if (!result) {
                    const url = new URL(`api/companies/${encodeURIComponent(corpCode)}/financial-statements`, base);
                    url.searchParams.set('year', String(year)); url.searchParams.set('report', '11011'); url.searchParams.set('scope', scope);
                    const response = await request(url, { signal: abort.signal, headers: { Accept: 'application/json' } });
                    if (!response.ok) {
                        if (response.status === 429 || response.status >= 500) stopped = true;
                        throw new Error('Annual statement failed');
                    }
                    result = await response.json() as AnnualResult;
                }
                years.push({ year, status: result.data?.length ? 'ok' : 'empty', data: result.data, stale: result.meta.stale });
            } catch (error) {
                if (current !== generation) return;
                if (error instanceof TypeError) stopped = true;
                years.push({ year, status: 'error', data: null, stale: false });
            }
        }
        if (current === generation) update({ loading: false, years });
    }
    return { load, cancel };
}
