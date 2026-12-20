export interface MetricRow {
    sj_div: string;
    account_id: string | null;
    account_nm: string;
    account_detail: string | null;
    thstrm_amount: string | null;
    thstrm_add_amount: string | null;
    currency: string | null;
}

const definitions = {
    revenue: { ids: ['ifrs-full_Revenue', 'ifrs-full_RevenueFromContractsWithCustomers'], names: ['매출액'] },
    operating: { ids: ['dart_OperatingIncomeLoss'], names: ['영업이익'] },
    profit: { ids: ['ifrs-full_ProfitLoss'], names: ['당기순이익'] },
} as const;

type MetricName = keyof typeof definitions;
const amountFor = (row: MetricRow, quarterly: boolean): string | null => quarterly ? row.thstrm_add_amount : row.thstrm_amount;

function decimal(value: string | null): string | null {
    if (value === null) return null;
    const text = value.trim();
    if (!/^-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?$/.test(text)) return null;
    const [whole = '', fraction = ''] = text.replaceAll(',', '').split('.');
    const negative = whole.startsWith('-');
    const digits = (negative ? whole.slice(1) : whole).replace(/^0+(?=\d)/, '');
    const trailing = fraction.replace(/0+$/, '');
    const zero = digits === '0' && !trailing;
    return `${negative && !zero ? '-' : ''}${digits}${trailing ? `.${trailing}` : ''}`;
}

function noDetail(value: string | null): boolean {
    return value === null || value.trim() === '' || value.trim() === '-';
}

function noStandardId(id: string | null): boolean {
    return id === null || id.trim() === '' || /^-\s*표준계정코드\s*미사용\s*-$/.test(id.trim());
}

export function selectMetric(rows: MetricRow[], metric: MetricName, quarterly: boolean): MetricRow | undefined {
    const definition = definitions[metric];
    const eligible = rows.filter(row => ['IS', 'CIS'].includes(row.sj_div) && noDetail(row.account_detail) &&
        (metric !== 'profit' || !/(?:비지배|지배기업|지배주주)/.test(row.account_nm)));
    const standard = eligible.filter(row => row.account_id !== null && (definition.ids as readonly string[]).includes(row.account_id));
    const named = eligible.filter(row => noStandardId(row.account_id) && (definition.names as readonly string[]).includes(row.account_nm.trim()));
    // Fallback is only eligible when no known standard account exists. When a
    // standard account exists, an exact-name row still guards against conflict.
    const candidates = standard.length ? [...standard, ...named] : named;
    if (!candidates.length) return undefined;
    const byStatement = new Map<string, MetricRow>();
    for (const row of candidates) {
        if (byStatement.has(row.sj_div)) return undefined;
        byStatement.set(row.sj_div, row);
    }
    const first = candidates[0];
    if (!first || decimal(amountFor(first, quarterly)) === null) return undefined;
    if (candidates.length > 1) {
        if (!first.currency?.trim()) return undefined;
        const expected = decimal(amountFor(first, quarterly));
        if (candidates.some(row => row.currency?.trim() !== first.currency?.trim() || decimal(amountFor(row, quarterly)) !== expected)) return undefined;
    }
    return byStatement.get('IS') ?? byStatement.get('CIS');
}

export function formatMetricAmount(value: string | null | undefined, currency: string | null | undefined): string {
    const normalized = decimal(value ?? null);
    if (normalized === null) return '—';
    const group = (digits: string) => digits.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    if (currency !== 'KRW' || normalized.includes('.')) {
        const [integer = '', fraction] = normalized.split('.');
        return `${group(integer)}${fraction === undefined ? '' : `.${fraction}`}${currency ? ` ${currency}` : ''}`;
    }
    const valueInt = BigInt(normalized);
    const sign = valueInt < 0n ? '-' : '';
    let rest = valueInt < 0n ? -valueInt : valueInt;
    const parts: string[] = [];
    for (const [unit, label] of [[1000000000000n, '조'], [100000000n, '억'], [10000n, '만']] as const) {
        const n = rest / unit;
        if (n) parts.push(`${group(String(n))}${label}`);
        rest %= unit;
    }
    if (rest || !parts.length) parts.push(`${group(String(rest))}원`);
    else parts.push('원');
    return sign + parts.join(' ').replace(/ 원$/, '원');
}

export function metricAmount(row: MetricRow | undefined, quarterly: boolean): string {
    return row ? formatMetricAmount(amountFor(row, quarterly), row.currency) : '—';
}

export function operatingMargin(revenue: MetricRow | undefined, operating: MetricRow | undefined, quarterly: boolean): string {
    if (!revenue || !operating || !revenue.currency?.trim() || revenue.currency.trim() !== operating.currency?.trim() || revenue.sj_div !== operating.sj_div) return '—';
    const revenueText = decimal(amountFor(revenue, quarterly));
    const operatingText = decimal(amountFor(operating, quarterly));
    if (!revenueText || !operatingText || !/^-?\d+$/.test(revenueText) || !/^-?\d+$/.test(operatingText)) return '—';
    const denominator = BigInt(revenueText), numerator = BigInt(operatingText);
    if (denominator === 0n) return '—';
    const negative = (denominator < 0n) !== (numerator < 0n);
    const absDenominator = denominator < 0n ? -denominator : denominator;
    const absNumerator = numerator < 0n ? -numerator : numerator;
    const scaled = (absNumerator * 10000n + absDenominator / 2n) / absDenominator;
    return `${negative && scaled !== 0n ? '-' : ''}${scaled / 100n}.${String(scaled % 100n).padStart(2, '0')}%`;
}
