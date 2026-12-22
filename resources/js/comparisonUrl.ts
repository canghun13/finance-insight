import { definitions, type Basis, type Metric } from './quarterlyTrends';

export type ComparisonConditions = { codes: string[]; mode: 'annual' | 'quarter'; scope: 'CFS' | 'OFS'; year: string; basis: Basis; metric: Metric };
export function readComparisonUrl(url: URL, currentYear: number): ComparisonConditions {
    const p = url.searchParams;
    const raw = (p.get('compare_codes') ?? '').split(',');
    const codes = [...new Set(raw.filter(code => /^\d{8}$/.test(code)))].slice(0, 3);
    const year = p.get('compare_year') ?? p.get('year') ?? '';
    const metric = p.get('compare_metric');
    const mode = p.get('compare_mode') === 'quarter' ? 'quarter' : 'annual';
    return { codes, mode, scope: (p.get('compare_scope') ?? p.get('scope')) === 'OFS' ? 'OFS' : 'CFS',
        year: /^\d{4}$/.test(year) && Number(year) >= (mode === 'quarter' ? 2017 : 2015) && Number(year) <= currentYear ? year : String(currentYear - 1),
        basis: p.get('compare_basis') === 'cumulative' ? 'cumulative' : 'quarter',
        metric: definitions.some(item => item[0] === metric) ? metric as Metric : 'revenue' };
}
export function saveComparisonUrl(url: URL, state: ComparisonConditions): URL {
    const next = new URL(url);
    if (state.codes.length) next.searchParams.set('compare_codes', state.codes.join(',')); else next.searchParams.delete('compare_codes');
    next.searchParams.set('compare_mode', state.mode); next.searchParams.set('compare_scope', state.scope);
    next.searchParams.set('compare_year', state.year); next.searchParams.set('compare_basis', state.basis); next.searchParams.set('compare_metric', state.metric);
    return next;
}
