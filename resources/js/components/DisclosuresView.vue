<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import type { Company } from '../company';
import { appBase, createDisclosureLoader, defaultFilters, filterError, makeDisclosureUrl, type DisclosureFilters, type DisclosureResult } from '../disclosures';
import CompanySearch from './CompanySearch.vue';
import DisclosureItems from './DisclosureItems.vue';
const props = defineProps<{ initialCompany: Company | null }>();
const company = ref<Company | null>(props.initialCompany);
const filters = ref<DisclosureFilters>({ ...defaultFilters(), corp_code: props.initialCompany?.corp_code ?? '' });
const state = ref<{ loading: boolean; result: DisclosureResult | null; error: boolean }>({ loading: false, result: null, error: false });
const validation = ref(''), searched = ref(false);
let applied: DisclosureFilters | null = null, currentPage = 1;
const loader = createDisclosureLoader(value => { state.value = value; });
function invalidate() { loader.cancel(); state.value = { loading: false, result: null, error: false }; searched.value = false; applied = null; validation.value = ''; }
watch(filters, invalidate, { deep: true, flush: 'sync' });
onBeforeUnmount(loader.cancel);
function selectCompany(value: Company) { company.value = value; filters.value.corp_code = value.corp_code; }
function clearCompany() { company.value = null; filters.value.corp_code = ''; }
function request(page: number) {
    if (!applied) return;
    currentPage = page;
    try { void loader.load(makeDisclosureUrl(appBase(), applied, page)); }
    catch { state.value = { loading: false, result: null, error: true }; }
}
function search() {
    const error = filterError(filters.value);
    if (error) { invalidate(); validation.value = error; return; }
    applied = { ...filters.value }; searched.value = true; validation.value = ''; request(1);
}
function reset() { company.value = null; filters.value = defaultFilters(); search(); }
watch(() => props.initialCompany?.corp_code, () => { company.value = props.initialCompany; filters.value.corp_code = props.initialCompany?.corp_code ?? ''; search(); }, { flush: 'sync' });
search();
</script>
<template>
    <div class="disclosures-view"><div class="page-heading"><div><div class="eyebrow"><span></span> DISCLOSURES</div><h1>공시정보</h1><p>기업의 주요 공시를 접수일 기준으로 살펴보세요.</p></div><span class="heading-badge">Open DART 제공</span></div>
        <section class="panel disclosure-filters" aria-labelledby="disclosure-filter-title"><div class="panel-heading"><div><h2 id="disclosure-filter-title">공시 검색</h2><p>기업을 선택하지 않으면 전체 공시를 조회합니다.</p></div></div>
            <div class="disclosure-filter-grid"><div class="disclosure-company-filter"><label for="disclosure-company-search">기업</label><CompanySearch id="disclosure-company" @select="selectCompany" /><div v-if="company" class="disclosure-selection"><strong>{{ company.corp_name }}</strong><span>{{ company.stock_code || company.corp_code }}</span><button type="button" aria-label="기업 선택 해제" @click="clearCompany">×</button></div></div>
                <label>시작일<input v-model="filters.start_date" type="date"></label><label>종료일<input v-model="filters.end_date" type="date"></label><label>시장 구분<select v-model="filters.market"><option value="">전체</option><option value="Y">유가증권</option><option value="K">코스닥</option><option value="N">코넥스</option><option value="E">기타</option></select></label><label>공시 유형<select v-model="filters.type"><option value="">전체</option><option value="A">정기공시</option><option value="B">주요사항보고</option><option value="C">발행공시</option><option value="D">지분공시</option><option value="E">기타공시</option><option value="F">외부감사관련</option><option value="G">펀드공시</option><option value="H">자산유동화</option><option value="I">거래소공시</option><option value="J">공정위공시</option></select></label></div>
            <div class="disclosure-actions"><p>전체 공시 조회는 최대 3개월까지 가능합니다.</p><button class="compare-button secondary" type="button" @click="reset">초기화</button><button class="compare-button" type="button" @click="search">조회하기</button></div><p v-if="validation" class="financial-message" role="alert">{{ validation }}</p>
        </section>
        <section class="panel disclosure-results" aria-labelledby="disclosure-results-title"><div class="panel-heading"><div><h2 id="disclosure-results-title">공시 목록</h2><p v-if="state.result">총 {{ state.result.pagination.total_count.toLocaleString() }}건 · 최신 접수일 순 <strong v-if="state.result.meta.stale" class="stale-label">· 이전 저장 자료</strong></p><p v-else>접수일 내림차순 · 페이지당 20건</p></div></div>
            <div v-if="state.loading" class="disclosure-skeleton" role="status" aria-label="공시를 불러오는 중"><i v-for="n in 5" :key="n"></i></div><p v-else-if="state.error" class="financial-message" role="alert">공시를 불러오지 못했습니다. 조회 조건과 기간을 확인해 주세요. <button type="button" class="retry-button" @click="request(currentPage)">다시 시도</button></p><p v-else-if="!searched" class="financial-message">조건을 설정한 후 조회해 주세요.</p><p v-else-if="!state.result?.data.length" class="financial-message" role="status">검색 결과가 없습니다.</p>
            <template v-else><DisclosureItems :items="state.result.data" /><nav class="disclosure-pagination" aria-label="공시 페이지"><button type="button" :disabled="state.result.pagination.page_no <= 1" @click="request(state.result.pagination.page_no - 1)">이전</button><span>{{ state.result.pagination.page_no }} / {{ state.result.pagination.total_page }}</span><button type="button" :disabled="state.result.pagination.page_no >= state.result.pagination.total_page" @click="request(state.result.pagination.page_no + 1)">다음</button></nav></template>
        </section><p class="data-note">출처: 금융감독원 Open DART · 공시 제목을 선택하면 DART 원문이 열립니다.</p>
    </div>
</template>
