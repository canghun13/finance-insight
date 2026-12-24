import type { Disclosure } from './disclosures';

export type WatchDisclosure = Disclosure & { corp_code: string; is_read: boolean; is_new: boolean; company_active: boolean; read_token: string };
export type WatchDisclosureResult = { data: WatchDisclosure[]; pagination: { page: number; per_page: number; total: number; last_page: number }; meta: { start_date: string; end_date: string; scanned_pages: number; scan_limit: number; truncated: boolean; partial: boolean; stale: boolean; watchlist_empty: boolean } };
export type WatchDisclosureState = { loading: boolean; result: WatchDisclosureResult | null; error: string };

export function watchDisclosureUrl(base: string, options: { corpCode: string; type: string; page: number; group?: string }): URL {
    const url = new URL('api/watchlist-disclosures', base);
    if (options.corpCode) url.searchParams.set('corp_code', options.corpCode);
    if (options.type) url.searchParams.set('type', options.type);
    if (options.group) url.searchParams.set('group', options.group);
    url.searchParams.set('page', String(options.page));
    return url;
}
export function createWatchDisclosureLoader(update: (state: WatchDisclosureState) => void) {
    let generation = 0, controller: AbortController | undefined;
    function cancel() { generation++; controller?.abort(); controller = undefined; }
    async function load(url: URL, request: typeof fetch = fetch) {
        cancel(); const current = generation; const active = new AbortController(); controller = active;
        update({ loading: true, result: null, error: '' });
        try {
            const response = await request(url, { signal: active.signal, credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(response.status === 401 ? '로그인 세션이 만료되었습니다. 다시 로그인해 주세요.' : '관심기업 공시를 불러오지 못했습니다.');
            const result = await response.json() as WatchDisclosureResult;
            if (current === generation) update({ loading: false, result, error: '' });
        } catch (error) {
            if (current === generation) update({ loading: false, result: null, error: error instanceof Error ? error.message : '관심기업 공시를 불러오지 못했습니다.' });
        }
    }
    return { load, cancel };
}

export async function markDisclosureRead(base: string, csrf: string, company: string, receipt: string, proof: string, request: typeof fetch = fetch): Promise<void> {
    if (!/^\d{8}$/.test(company) || !/^\d{14}$/.test(receipt)) throw new Error('공시 정보를 확인할 수 없습니다.');
    const response = await request(new URL(`api/watchlist-disclosures/${company}/${receipt}/read`, base), {
        method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ token: proof }),
    });
    if (!response.ok) throw new Error(response.status === 401 ? '로그인 세션이 만료되었습니다.' : response.status === 422 ? '공시 정보가 만료되었습니다. 목록을 다시 불러와 주세요.' : '읽음 상태를 저장하지 못했습니다.');
}
