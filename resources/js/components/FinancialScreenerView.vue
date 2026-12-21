<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Company } from '../company';
import type { WatchlistCompany } from '../useWatchlist';
import { createLoader, defaults, displayScaled, readFilters, requestUrl, saveFilters, screenerFields, type ScreenerFilters } from '../financialScreener';

defineProps<{ authenticated: boolean; authChecking: boolean; watchedCompanies: WatchlistCompany[]; watchLoaded: boolean; watchLoading: boolean; watchPending: string[]; watchError: string }>();
defineEmits<{ select: [company: Company]; login: []; toggle: [company: Company, remove: boolean]; watchRetry: [] }>();
type Row = Company & { currency: string | null; collected_at: string; complete: boolean } & Record<string, string | boolean | null>;
type Result = { data: Row[]; pagination: { page: number; last_page: number; total: number }; coverage: { count: number; active_companies: number; incomplete: number; oldest: string | null; newest: string | null; latest_run: { status: string; success: number; missing: number; failed: number } | null } };
const filters = ref<ScreenerFilters>(readFilters(new URL(window.location.href)));
const form = ref({ ...filters.value });
const state = ref<{ loading: boolean; data: Result | null; error: boolean }>({ loading: false, data: null, error: false });
const exporting = ref(false), exportError = ref('');
async function exportResults() {
    if (exporting.value || !state.value.data?.pagination.total) return;
    exporting.value = true; exportError.value = '';
    try {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
        if (!base) throw new Error();
        const url = requestUrl(base, filters.value); url.pathname += '/export';
        const response = await fetch(url, { headers: { Accept: 'text/csv' } });
        if (!response.ok) throw new Error();
        const objectUrl = URL.createObjectURL(await response.blob());
        const link = document.createElement('a'); link.href = objectUrl; link.download = 'financial-screener.csv'; link.click();
        setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
    } catch { exportError.value = 'CSV 다운로드에 실패했습니다. 다시 시도해 주세요.'; }
    finally { exporting.value = false; }
}
const loader = createLoader(value => { state.value = value; });
function request() { const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content; if (base) void loader.load(requestUrl(base, filters.value)); else state.value = { loading: false, data: null, error: true }; }
function apply(next: ScreenerFilters) { filters.value = { ...next }; form.value = { ...next }; const url = saveFilters(new URL(window.location.href), next); if (url.href !== location.href) history.pushState({}, '', url); request(); }
function search() { apply({ ...form.value, page: '1' }); }
function reset() { apply(defaults()); }
function restore() { filters.value = readFilters(new URL(location.href)); form.value = { ...filters.value }; request(); }
onMounted(() => { window.addEventListener('popstate', restore); request(); });
onBeforeUnmount(() => { window.removeEventListener('popstate', restore); loader.cancel(); });
</script>
<template>
    <div class="screener-view"><div class="page-heading"><div><div class="eyebrow"><span></span> SCREENER</div><h1>재무 스크리너</h1><p>저장된 연간 재무정보로 기업을 찾아보세요.</p></div></div>
        <form class="panel screener-filters" @submit.prevent="search"><div class="screener-basic"><label>사업연도<input v-model="form.year" type="number" min="2015" :max="new Date().getFullYear()" required></label><label>재무제표<select v-model="form.scope"><option value="CFS">연결</option><option value="OFS">별도</option></select></label><label>기업명 또는 종목코드<input v-model="form.q" maxlength="100" placeholder="기업 검색"></label><label>정렬 기준<select v-model="form.sort"><option value="corp_name">기업명</option><option value="stock_code">종목코드</option><option v-for="field in screenerFields" :key="field[0]" :value="field[0]">{{ field[1] }}</option></select></label><label>정렬 방향<select v-model="form.direction"><option value="asc">오름차순</option><option value="desc">내림차순</option></select></label></div>
            <details><summary>재무 조건 설정</summary><p>금액은 원화(KRW) 원 단위 정수입니다. 금액 조건 또는 금액 정렬 시 원화 기업만 표시합니다. 비율은 % 기준 소수 둘째 자리까지 입력합니다.</p><div class="screener-grid"><fieldset v-for="field in screenerFields" :key="field[0]"><legend>{{ field[1] }} ({{ field[2] }})</legend><label>최소<input v-model="form[`${field[0]}_min`]" type="number" :step="field[2] === '%' ? '0.01' : '1'"></label><label>최대<input v-model="form[`${field[0]}_max`]" type="number" :step="field[2] === '%' ? '0.01' : '1'"></label></fieldset></div></details><div class="screener-actions"><button type="button" class="compare-button secondary" @click="reset">초기화</button><button class="compare-button" type="submit">조회</button></div>
        </form>
        <section class="panel screener-results" aria-labelledby="screener-title" :aria-busy="state.loading"><div class="panel-heading"><div><h2 id="screener-title">검색 결과</h2><p v-if="state.data">{{ state.data.pagination.total.toLocaleString() }}개 기업 · 수집 {{ state.data.coverage.count.toLocaleString() }} / 활성 {{ state.data.coverage.active_companies.toLocaleString() }}개 · 불완전 {{ state.data.coverage.incomplete.toLocaleString() }}개 · 기준 {{ state.data.coverage.oldest || '—' }} ~ {{ state.data.coverage.newest || '—' }}</p><p v-if="state.data?.coverage.latest_run">최근 수집 {{ state.data.coverage.latest_run.status === 'completed' ? '완료' : state.data.coverage.latest_run.status === 'running' ? '진행 중' : '중단' }} · 연결·별도 합계 성공 {{ state.data.coverage.latest_run.success }}, 누락 {{ state.data.coverage.latest_run.missing }}, 실패 {{ state.data.coverage.latest_run.failed }}</p></div></div><p v-if="watchError && authenticated" class="directory-error" role="alert">{{ watchError }} <button type="button" class="retry-button" @click="$emit('watchRetry')">다시 불러오기</button></p>
            <button type="button" class="compare-button secondary" :disabled="state.loading || exporting || !state.data?.pagination.total" @click="exportResults">{{ exporting ? '다운로드 준비 중…' : '전체 결과 CSV 다운로드' }}</button><p v-if="exportError" role="alert">{{ exportError }}</p>
            <p v-if="state.loading" class="directory-message" role="status">기업을 불러오는 중입니다.</p><p v-else-if="state.error" class="directory-message" role="alert">조회할 수 없습니다. 입력 조건을 확인해 주세요. <button type="button" class="retry-button" @click="request">다시 시도</button></p><template v-else-if="state.data"><p v-if="!state.data.coverage.count" class="directory-message" role="status">선택한 연도와 재무제표의 수집 자료가 없습니다.</p><p v-else-if="!state.data.data.length" class="directory-message" role="status">조건에 맞는 기업이 없습니다.</p><div v-else class="statement-scroll screener-table" tabindex="0" aria-label="스크리너 결과 가로 스크롤"><table><caption>연간 사업보고서 기준 · 금액은 표시된 통화 단위 · —는 계산 불가</caption><thead><tr><th scope="col">기업</th><th scope="col">관심</th><th scope="col">통화</th><th v-for="field in screenerFields" :key="field[0]" scope="col">{{ field[1] }}</th></tr></thead><tbody><tr v-for="company in state.data.data" :key="company.corp_code"><th scope="row"><button type="button" class="retry-button" @click="$emit('select', company)">{{ company.corp_name }} · {{ company.stock_code }}</button></th><td><button v-if="!authenticated && !authChecking" type="button" class="retry-button" :aria-label="`${company.corp_name} 관심기업 등록 로그인`" @click="$emit('login')">☆ 로그인</button><button v-else type="button" class="retry-button" :disabled="authChecking || !watchLoaded || watchLoading || watchPending.includes(company.corp_code)" :aria-pressed="watchedCompanies.some(c => c.corp_code === company.corp_code)" :aria-label="`${company.corp_name} 관심기업 변경`" @click="$emit('toggle', company, watchedCompanies.some(c => c.corp_code === company.corp_code))">{{ watchedCompanies.some(c => c.corp_code === company.corp_code) ? '★' : '☆' }}</button></td><td>{{ company.currency || '—' }}</td><td v-for="field in screenerFields" :key="field[0]">{{ displayScaled(company[field[0]] as string | null, field[2] === '%') }}</td></tr></tbody></table></div><nav v-if="state.data.coverage.count" class="disclosure-pagination" aria-label="스크리너 페이지"><button type="button" :disabled="Number(filters.page) <= 1" @click="apply({ ...filters, page: String(Number(filters.page) - 1) })">이전</button><span>{{ state.data.pagination.page }} / {{ state.data.pagination.last_page }}</span><button type="button" :disabled="Number(filters.page) >= state.data.pagination.last_page" @click="apply({ ...filters, page: String(Number(filters.page) + 1) })">다음</button></nav></template>
        </section>
    </div>
</template>
