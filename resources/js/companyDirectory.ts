import type { Company } from './company';

export type DirectoryFilters = { q: string; sort: 'corp_name' | 'stock_code'; direction: 'asc' | 'desc'; page: number };
export type DirectoryResult = { data: Company[]; pagination: { page: number; per_page: number; total: number; last_page: number } };
export type DirectoryState = { loading: boolean; result: DirectoryResult | null; error: boolean };

export function readDirectoryFilters(url: URL): DirectoryFilters {
    const params = url.searchParams;
    const q = params.get('company_q')?.trim() ?? '';
    const rawPage = params.get('company_page') ?? '';
    const page = /^\d+$/.test(rawPage) ? Number(rawPage) : 1;
    return {
        q: Array.from(q).slice(0, 100).join(''),
        sort: params.get('company_sort') === 'stock_code' ? 'stock_code' : 'corp_name',
        direction: params.get('company_direction') === 'desc' ? 'desc' : 'asc',
        page: Number.isSafeInteger(page) && page >= 1 && page <= 100000 ? page : 1,
    };
}

export function saveDirectoryFilters(url: URL, filters: DirectoryFilters): URL {
    const next = new URL(url);
    if (filters.q) next.searchParams.set('company_q', filters.q); else next.searchParams.delete('company_q');
    next.searchParams.set('company_sort', filters.sort);
    next.searchParams.set('company_direction', filters.direction);
    next.searchParams.set('company_page', String(filters.page));
    return next;
}

export function directoryUrl(base: string, filters: DirectoryFilters): URL {
    const url = new URL('api/companies', base);
    if (filters.q) url.searchParams.set('q', filters.q);
    url.searchParams.set('sort', filters.sort);
    url.searchParams.set('direction', filters.direction);
    url.searchParams.set('page', String(filters.page));
    return url;
}

export function createDirectoryLoader(update: (state: DirectoryState) => void) {
    let generation = 0;
    let controller: AbortController | undefined;
    function cancel() { generation++; controller?.abort(); controller = undefined; }
    async function load(url: URL, request: typeof fetch = fetch) {
        cancel();
        const current = generation;
        controller = new AbortController();
        update({ loading: true, result: null, error: false });
        try {
            const response = await request(url, { signal: controller.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Request failed');
            const result = await response.json() as DirectoryResult;
            if (current === generation) update({ loading: false, result, error: false });
        } catch {
            if (current === generation) update({ loading: false, result: null, error: true });
        }
    }
    return { load, cancel };
}
