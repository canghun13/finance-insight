export type Disclosure = { corp_cls: string | null; corp_name: string; corp_code: string | null; stock_code: string | null; report_nm: string; rcept_no: string; flr_nm: string | null; rcept_dt: string };
export type DisclosureResult = { data: Disclosure[]; pagination: { page_no: number; page_count: number; total_count: number; total_page: number }; meta: { fetched_at: string; stale: boolean } };
export type DisclosureFilters = { corp_code: string; start_date: string; end_date: string; market: string; type: string };
function localDate(date: Date): string { return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`; }
export function defaultFilters(today = new Date()): DisclosureFilters {
    const end = new Date(today.getFullYear(), today.getMonth(), today.getDate());
    const start = new Date(end); start.setDate(start.getDate() - 29);
    return { corp_code: '', start_date: localDate(start), end_date: localDate(end), market: '', type: '' };
}
export function disclosureUrl(receipt: string): string | null {
    return /^\d{14}$/.test(receipt) ? `https://dart.fss.or.kr/dsaf001/main.do?rcpNo=${receipt}` : null;
}
export function displayDate(date: string): string { return /^\d{8}$/.test(date) ? `${date.slice(0, 4)}.${date.slice(4, 6)}.${date.slice(6, 8)}` : '—'; }
export function marketName(market: string | null): string { return ({ Y: '유가', K: '코스닥', N: '코넥스', E: '기타' } as Record<string, string>)[market ?? ''] ?? '—'; }
export function filterError(filters: DisclosureFilters): string {
    if (!filters.start_date || !filters.end_date || filters.start_date > filters.end_date) return '조회 기간을 확인해 주세요.';
    if (!filters.corp_code) {
        const [year, month, day] = filters.end_date.split('-').map(Number);
        if (!year || !month || !day) return '조회 기간을 확인해 주세요.';
        const first = new Date(Date.UTC(year, month - 4, 1));
        const last = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate();
        const min = `${first.getUTCFullYear()}-${String(first.getUTCMonth() + 1).padStart(2, '0')}-${String(Math.min(day, last)).padStart(2, '0')}`;
        if (filters.start_date < min) return '기업을 선택하지 않으면 최대 3개월까지 조회할 수 있습니다.';
    }
    return '';
}
export function makeDisclosureUrl(base: string, filters: DisclosureFilters, page = 1): URL {
    const url = new URL('api/disclosures', base);
    for (const [key, value] of Object.entries(filters)) if (value) url.searchParams.set(key, value);
    url.searchParams.set('page', String(page));
    return url;
}
export function createDisclosureLoader(update: (state: { loading: boolean; result: DisclosureResult | null; error: boolean }) => void) {
    let generation = 0, controller: AbortController | undefined;
    function cancel() { generation++; controller?.abort(); controller = undefined; }
    async function load(url: URL, request: typeof fetch = fetch) {
        cancel(); const current = generation; const active = new AbortController(); controller = active;
        update({ loading: true, result: null, error: false });
        try {
            const response = await request(url, { signal: active.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Request failed');
            const result = await response.json() as DisclosureResult;
            if (current === generation) update({ loading: false, result, error: false });
        } catch {
            if (current === generation) update({ loading: false, result: null, error: true });
        }
    }
    return { load, cancel };
}
export function appBase(): string {
    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
    if (!base) throw new Error('Missing app base URL');
    return base;
}
