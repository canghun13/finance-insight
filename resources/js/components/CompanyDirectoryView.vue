<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Company } from '../company';
import type { WatchlistCompany } from '../useWatchlist';
import { createDirectoryLoader, directoryUrl, readDirectoryFilters, saveDirectoryFilters, type DirectoryFilters, type DirectoryState } from '../companyDirectory';
import AppIcon from './AppIcon.vue';

defineProps<{ authenticated: boolean; authChecking: boolean; watchedCompanies: WatchlistCompany[]; watchLoaded: boolean; watchLoading: boolean; watchPending: string[]; watchError: string }>();
const emit = defineEmits<{ select: [company: Company]; login: []; toggle: [company: Company, remove: boolean]; watchRetry: [] }>();
const filters = ref<DirectoryFilters>(readDirectoryFilters(new URL(window.location.href)));
const input = ref(filters.value.q);
const validation = ref('');
const state = ref<DirectoryState>({ loading: false, result: null, error: false });
const loader = createDirectoryLoader(value => { state.value = value; });

function request() {
    try {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
        if (!base) throw new Error('Missing app base URL');
        void loader.load(directoryUrl(base, filters.value));
    } catch { state.value = { loading: false, result: null, error: true }; }
}
function apply(next: DirectoryFilters) {
    filters.value = next; input.value = next.q; validation.value = '';
    const url = saveDirectoryFilters(new URL(window.location.href), next);
    if (url.href !== window.location.href) history.pushState({}, '', url);
    request();
}
function search() {
    const q = input.value.trim();
    if (Array.from(q).length > 100) { validation.value = '검색어는 100자 이내로 입력해 주세요.'; return; }
    apply({ ...filters.value, q, page: 1 });
}
function changeSort(event: Event) {
    const value = (event.target as HTMLSelectElement).value;
    const [sort, direction] = value.split(':');
    apply({ ...filters.value, sort: sort === 'stock_code' ? 'stock_code' : 'corp_name', direction: direction === 'desc' ? 'desc' : 'asc', page: 1 });
}
function restore() { filters.value = readDirectoryFilters(new URL(window.location.href)); input.value = filters.value.q; validation.value = ''; request(); }
onMounted(() => { window.addEventListener('popstate', restore); request(); });
onBeforeUnmount(() => { window.removeEventListener('popstate', restore); loader.cancel(); });
</script>

<template>
    <div class="company-directory">
        <div class="page-heading"><div><div class="eyebrow"><span></span> COMPANIES</div><h1>기업 검색</h1><p>기업명이나 종목코드로 관심 있는 기업을 찾아보세요.</p></div></div>
        <section class="panel directory-filters" aria-label="기업 검색 조건">
            <form class="directory-form" role="search" @submit.prevent="search"><label for="directory-query">기업명 또는 종목코드</label><div class="directory-search"><input id="directory-query" v-model="input" maxlength="100" placeholder="기업명 또는 종목코드 입력" autocomplete="off"><button class="compare-button" type="submit">검색</button></div><p v-if="validation" class="directory-error" role="alert">{{ validation }}</p></form>
            <label class="directory-sort">정렬<select :value="`${filters.sort}:${filters.direction}`" @change="changeSort"><option value="corp_name:asc">기업명 오름차순</option><option value="corp_name:desc">기업명 내림차순</option><option value="stock_code:asc">종목코드 오름차순</option><option value="stock_code:desc">종목코드 내림차순</option></select></label>
        </section>
        <section class="panel directory-results" aria-labelledby="directory-results-title" :aria-busy="state.loading">
            <div class="panel-heading"><div><h2 id="directory-results-title">기업 목록</h2><p v-if="state.result">총 {{ state.result.pagination.total.toLocaleString() }}개 기업</p><p v-else>활성 기업 · 페이지당 20개</p></div></div>
            <p v-if="watchError && authenticated" class="directory-error" role="alert">{{ watchError }} <button type="button" class="retry-button" @click="$emit('watchRetry')">관심기업 다시 불러오기</button></p>
            <p v-if="state.loading" class="directory-message" role="status">기업 목록을 불러오는 중입니다.</p>
            <p v-else-if="state.error" class="directory-message" role="alert">기업 목록을 불러오지 못했습니다. <button type="button" class="retry-button" @click="request">다시 시도</button></p>
            <template v-else-if="state.result">
                <p v-if="!state.result.data.length" class="directory-message" role="status">{{ state.result.pagination.total ? '이 페이지에 표시할 기업이 없습니다. 이전 페이지를 확인해 주세요.' : '검색 결과가 없습니다.' }}</p>
                <ul v-else class="directory-list"><li v-for="company in state.result.data" :key="company.corp_code"><button type="button" class="directory-company" @click="$emit('select', company)"><span class="directory-icon"><AppIcon name="chart" :size="18" /></span><span><strong>{{ company.corp_name }}</strong><small>{{ company.stock_code }}</small></span></button><button v-if="!authenticated && !authChecking" type="button" class="directory-watch" :aria-label="`${company.corp_name} 관심기업 등록을 위해 로그인`" @click="$emit('login')">☆ <span>관심기업</span></button><button v-else type="button" class="directory-watch" :disabled="authChecking || !watchLoaded || watchLoading || watchPending.includes(company.corp_code)" :aria-pressed="watchedCompanies.some(c => c.corp_code === company.corp_code)" :aria-label="`${company.corp_name} ${watchedCompanies.some(c => c.corp_code === company.corp_code) ? '관심기업 해제' : '관심기업 등록'}`" @click="emit('toggle', company, watchedCompanies.some(c => c.corp_code === company.corp_code))">{{ watchPending.includes(company.corp_code) ? '처리 중…' : watchedCompanies.some(c => c.corp_code === company.corp_code) ? '★' : '☆' }} <span>관심기업</span></button></li></ul>
                <nav v-if="state.result.pagination.total || state.result.pagination.page > 1" class="disclosure-pagination directory-pagination" aria-label="기업 목록 페이지"><button type="button" :disabled="filters.page <= 1" @click="apply({ ...filters, page: filters.page - 1 })">이전</button><span aria-live="polite">{{ state.result.pagination.page }} / {{ state.result.pagination.last_page }}</span><button type="button" :disabled="filters.page >= state.result.pagination.last_page" @click="apply({ ...filters, page: filters.page + 1 })">다음</button></nav>
            </template>
        </section>
    </div>
</template>
