import { ref, watch, type Ref } from 'vue';
import type { AuthUser } from './auth';
import type { Company } from './company';

export type WatchlistCompany = Company & { is_active: boolean; group_id?: number | null };

export function useWatchlist(user: Ref<AuthUser | null>, refreshAuth: () => Promise<void>) {
    const companies = ref<WatchlistCompany[]>([]);
    const loading = ref(false);
    const loaded = ref(false);
    const error = ref('');
    const pending = ref<string[]>([]);
    let generation = 0;
    let sessionGeneration = 0;

    async function request(path = '', method = 'GET') {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
        const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
        if (!base || !token) throw new Error('설정을 확인할 수 없습니다.');
        const response = await fetch(new URL(`api/watchlist${path}`, base), {
            method, credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json', ...(method !== 'GET' ? { 'X-CSRF-TOKEN': token } : {}) },
        });
        if (response.status === 401) { void refreshAuth(); throw new Error('로그인 세션이 만료되었습니다. 다시 로그인해 주세요.'); }
        if (response.status === 419) throw new Error('보안 세션이 만료되었습니다. 페이지를 새로고침해 주세요.');
        if (response.status === 422) throw new Error('비활성 기업은 관심기업으로 등록할 수 없습니다.');
        if (response.status === 404) throw new Error('존재하지 않는 기업입니다.');
        if (!response.ok) throw new Error('관심기업 요청을 처리하지 못했습니다. 다시 시도해 주세요.');
        return response.json();
    }

    async function reload() {
        if (!user.value) return;
        const current = ++generation;
        loading.value = true; error.value = '';
        try {
            const data = await request();
            if (current === generation) { companies.value = data.companies; loaded.value = true; }
        } catch (e) {
            if (current === generation) { loaded.value = false; error.value = e instanceof Error ? e.message : '목록을 불러오지 못했습니다.'; }
        } finally { if (current === generation) loading.value = false; }
    }

    async function toggle(company: Company, remove: boolean) {
        if (!user.value || pending.value.includes(company.corp_code)) return;
        const identity = user.value.id;
        const session = sessionGeneration;
        pending.value = [...pending.value, company.corp_code]; error.value = '';
        try {
            await request(`/${encodeURIComponent(company.corp_code)}`, remove ? 'DELETE' : 'POST');
            if (user.value?.id === identity && session === sessionGeneration) {
                if (remove) {
                    companies.value = companies.value.filter(
                        c => c.corp_code !== company.corp_code
                    );
                } else if (!companies.value.some(c => c.corp_code === company.corp_code)) {
                    companies.value = [
                        ...companies.value,
                        { ...company, is_active: true },
                    ].sort((a, b) => a.corp_name.localeCompare(b.corp_name, 'ko'));
                }
            }
        } catch (e) {
            if (user.value?.id === identity && session === sessionGeneration) error.value = e instanceof Error ? e.message : '요청을 처리하지 못했습니다.';
        } finally {
            if (user.value?.id === identity && session === sessionGeneration) pending.value = pending.value.filter(code => code !== company.corp_code);
        }
    }

    watch(() => user.value?.id, id => {
        ++generation; ++sessionGeneration; companies.value = []; loaded.value = false; loading.value = false; error.value = ''; pending.value = [];
        if (id) void reload();
    }, { immediate: true, flush: 'sync' });

    return { companies, loading, loaded, error, pending, reload, toggle };
}
