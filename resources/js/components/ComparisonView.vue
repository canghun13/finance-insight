<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Company } from '../company';
import type { MetricRow } from '../financialMetrics';
import type { TrendPoint, TrendYear } from '../financialTrends';
import { addCompany, annualPoint, canCompare, colors, comparisonPoints, createSequentialLoader, hasValues, metricKeys, metricLabels, removeCompany, type LoadState, type MetricKey } from '../comparison';
import CompanySearch from './CompanySearch.vue';
import FinancialChart from './FinancialChart.vue';
import QuarterlyPanel from './QuarterlyPanel.vue';
import { readComparisonUrl, saveComparisonUrl } from '../comparisonUrl';
import type { Basis, Metric } from '../quarterlyTrends';
import ComparisonPresets from './ComparisonPresets.vue';
import type { ComparisonConditions } from '../comparisonUrl';
import { csvId, csvNumber, downloadCsv, type CsvCell } from '../csvExport';
defineProps<{ userId: number | null }>();
defineEmits<{ login: [] }>();

const currentYear = new Date().getFullYear();
const initial = readComparisonUrl(new URL(window.location.href), currentYear);
const comparisonMode = ref<'annual' | 'quarter'>(initial.mode);
const years = Array.from({ length: currentYear - 2014 }, (_, i) => String(currentYear - i));
const year = ref(initial.year);
const scope = ref(initial.scope);
const quarterBasis = ref<Basis>(initial.basis);
const quarterMetric = ref<Metric>(initial.metric);
const selected = ref<Company[]>([]), selectionNotice = ref('');
const exportError = ref('');
const lastCompared = ref<ComparisonConditions | null>(null);
function currentConditions(): ComparisonConditions { return { codes: selected.value.map(c => c.corp_code), mode: comparisonMode.value, scope: scope.value, year: String(year.value), basis: quarterBasis.value, metric: quarterMetric.value }; }
const basic = ref<Record<string, LoadState<TrendPoint>>>({});
const trends = ref<Record<string, LoadState<TrendPoint[]>>>({});
const basicStarted = ref(false), trendsStarted = ref(false);
const basicLoader = createSequentialLoader<TrendPoint>((code, state) => { basic.value = { ...basic.value, [code]: state }; });
const trendLoader = createSequentialLoader<TrendPoint[]>((code, state) => { trends.value = { ...trends.value, [code]: state }; });
const busy = computed(() => [...Object.values(basic.value), ...Object.values(trends.value)].some(item => item.status === 'pending' || item.status === 'loading'));
function reset() {
	lastCompared.value = null; exportError.value = ''; basicLoader.cancel(); trendLoader.cancel(); basic.value = {}; trends.value = {}; basicStarted.value = false; trendsStarted.value = false;
}
watch([selected, year, scope, comparisonMode], reset, { flush: 'sync' });
watch(comparisonMode, mode => { if (mode === 'quarter' && Number(year.value) < 2017) year.value = '2017'; }, { flush: 'sync' });
let restoring = false;
let restoreGeneration = 0;
let restoreAbort: AbortController | undefined;
const restoringSelection = ref(false);
function persist() {
	if (restoring) return;
	const next = saveComparisonUrl(new URL(window.location.href), { codes: selected.value.map(c => c.corp_code), mode: comparisonMode.value, scope: scope.value, year: year.value, basis: quarterBasis.value, metric: quarterMetric.value });
	if (next.href !== window.location.href) history.replaceState({}, '', next);
}
watch([selected, year, scope, comparisonMode, quarterBasis, quarterMetric], persist, { flush: 'sync' });
async function restore(force = false) {
	const state = readComparisonUrl(new URL(window.location.href), currentYear);
	if (!force && !restoring && state.codes.join(',') === selected.value.map(c => c.corp_code).join(',')
		&& state.mode === comparisonMode.value && state.scope === scope.value && state.year === year.value
		&& state.basis === quarterBasis.value && state.metric === quarterMetric.value) return;
	const generation = ++restoreGeneration;
	restoreAbort?.abort(); restoreAbort = new AbortController();
	restoring = true; restoringSelection.value = true; selectionNotice.value = '';
	selected.value = []; comparisonMode.value = state.mode; scope.value = state.scope; year.value = state.year; quarterBasis.value = state.basis; quarterMetric.value = state.metric;
	try {
		if (state.codes.length) {
			const url = urlForSelection(state.codes);
			const response = await fetch(url, { signal: restoreAbort.signal, headers: { Accept: 'application/json' } });
			if (!response.ok) throw new Error('selection');
			const body = await response.json() as { data: Company[] };
			if (generation !== restoreGeneration) return;
			const found = new Map(body.data.filter(c => state.codes.includes(c.corp_code)).map(c => [c.corp_code, c]));
			selected.value = state.codes.flatMap(code => { const company = found.get(code); return company ? [company] : []; });
			if (selected.value.length !== state.codes.length) selectionNotice.value = '일부 기업을 찾을 수 없습니다.';
		}
		if (generation !== restoreGeneration) return;
		restoring = false; persist();
		if (state.mode === 'annual' && canCompare(selected.value)) compare();
		if (state.mode === 'quarter' && canCompare(selected.value)) lastCompared.value = currentConditions();
	} catch {
		if (generation === restoreGeneration) { restoring = false; selectionNotice.value = '비교 기업을 불러오지 못했습니다. 새로고침해 주세요.'; }
	} finally { if (generation === restoreGeneration) { restoring = false; restoringSelection.value = false; } }
}
function urlForSelection(codes: string[]): URL {
	const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
	if (!base) throw new Error('Missing app base URL');
	const url = new URL('api/companies/compare-selection', base);
	url.searchParams.set('codes', codes.join(','));
	return url;
}
function onPopstate() { void restore(); }
function loadPreset(conditions: ComparisonConditions) {
	const next = saveComparisonUrl(new URL(location.href), conditions);
	history.pushState({}, '', next);
	void restore(true);
}
watch([selected, year, scope, comparisonMode, quarterBasis, quarterMetric], () => {
	if (!restoring && comparisonMode.value === 'quarter' && canCompare(selected.value)) lastCompared.value = currentConditions();
});
onMounted(() => { window.addEventListener('popstate', onPopstate); void restore(); });
onBeforeUnmount(() => { restoreGeneration++; restoreAbort?.abort(); window.removeEventListener('popstate', onPopstate); reset(); });
function add(company: Company) {
	const next = addCompany(selected.value, company);
	if (next === selected.value) { selectionNotice.value = selected.value.some(c => c.corp_code === company.corp_code) ? '이미 선택한 기업입니다.' : '최대 3개 기업까지 선택할 수 있습니다.'; return; }
	selectionNotice.value = ''; selected.value = next;
}
function remove(code: string) { selectionNotice.value = ''; selected.value = removeCompany(selected.value, code); }
function urlFor(company: Company, path: string): URL {
	const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
	if (!base) throw new Error('Missing app base URL');
	return new URL(`api/companies/${encodeURIComponent(company.corp_code)}/${path}`, base);
}
async function get<T>(url: URL, signal: AbortSignal): Promise<T> {
	const response = await fetch(url, { signal, headers: { Accept: 'application/json' } });
	if (!response.ok) throw new Error('Request failed');
	return await response.json() as T;
}
type Meta = { fetched_at: string; stale: boolean };
function compare() {
	if (!canCompare(selected.value) || busy.value) return;
	lastCompared.value = currentConditions();
	basic.value = {}; basicStarted.value = true;
	const selectedYear = year.value, selectedScope = scope.value;
	void basicLoader.run([...selected.value], async (company, signal) => {
		const url = urlFor(company, 'financial-statements');
		url.searchParams.set('year', selectedYear); url.searchParams.set('report', '11011'); url.searchParams.set('scope', selectedScope);
		const result = await get<{ data: MetricRow[] | null; meta: Meta }>(url, signal);
		const point = annualPoint(Number(selectedYear), result.data, result.meta);
		return { data: point, empty: !hasValues(point), stale: result.meta.stale };
	});
}
function compareTrends() {
	if (!canCompare(selected.value) || busy.value) return;
	trends.value = {}; trendsStarted.value = true;
	const selectedScope = scope.value;
	void trendLoader.run([...selected.value], async (company, signal) => {
		const url = urlFor(company, 'financial-trends'); url.searchParams.set('scope', selectedScope);
		const result = await get<{ data: TrendYear[] }>(url, signal);
		const points = comparisonPoints(result.data);
		return { data: points, empty: !points.some(hasValues), stale: result.data.some(item => item.meta.stale) };
	});
}
function status<T>(item: LoadState<T> | undefined): string {
	if (!item) return '조회 전';
	return ({ pending: '대기 중', loading: '조회 중', success: '조회 완료', empty: '표시할 자료 없음', error: '조회 실패' })[item.status] + (item.stale ? ' · 이전 저장 자료' : '');
}
function progress<T>(states: Record<string, LoadState<T>>): string {
	const done = Object.values(states).filter(item => ['success', 'empty', 'error'].includes(item.status)).length;
	const active = selected.value.find(c => states[c.corp_code]?.status === 'loading');
	return `${done} / ${selected.value.length}개 기업 완료${active ? ` · ${active.corp_name} 조회 중` : ''}`;
}
const trendYears = computed(() => [...new Set(Object.values(trends.value).flatMap(state => state.data?.map(point => point.year) ?? []))].sort((a, b) => a - b));
const basicHasData = computed(() => Object.values(basic.value).some(state => state.status === 'success'));
const trendsHaveData = computed(() => Object.values(trends.value).some(state => state.status === 'success'));
function exportComparison(trend: boolean) {
	if (busy.value || !(trend ? trendsHaveData.value : basicHasData.value)) return;
	try {
		const data: CsvCell[][] = [['기업명', '종목코드', '고유번호', '사업연도', '보고서', '재무제표', '통화', '금액 단위', '매출액', '영업이익', '당기순이익', '영업이익률(%)', '조회 상태']];
		for (const company of selected.value) {
			const state = trend ? trends.value[company.corp_code] : basic.value[company.corp_code];
			const entries = trend ? (trends.value[company.corp_code]?.data ?? []) : (basic.value[company.corp_code]?.data ? [basic.value[company.corp_code]!.data!] : []);
			if (!entries.length) data.push([company.corp_name, csvId(company.stock_code), csvId(company.corp_code), trend ? '' : year.value, '사업보고서 (11011)', scope.value, 'KRW', '원문 통화 단위', '', '', '', '', status<TrendPoint | TrendPoint[]>(state)]);
			for (const point of entries) data.push([company.corp_name, csvId(company.stock_code), csvId(company.corp_code), point.year, '사업보고서 (11011)', scope.value, 'KRW', '원문 통화 단위', csvNumber(point.revenueRaw), csvNumber(point.operatingRaw), csvNumber(point.profitRaw), csvNumber(point.marginText === '—' ? null : point.marginText.slice(0, -1)), status<TrendPoint | TrendPoint[]>(state)]);
		}
		downloadCsv(trend ? 'comparison-trends' : 'comparison', data); exportError.value = '';
	} catch { exportError.value = 'CSV 파일을 만들지 못했습니다.'; }
}
const currencyOmitted = computed(() => [...Object.values(basic.value).flatMap(s => s.data ? [s.data] : []), ...Object.values(trends.value).flatMap(s => s.data ?? [])].some(point => point.omittedCurrency));
function textValue(point: TrendPoint | undefined, key: MetricKey): string { return point ? point[`${key}Text`] : '—'; }
function basicSeries(key: MetricKey) {
	return selected.value.map((company, index) => ({ label: company.corp_name, color: colors[index]!, values: [basic.value[company.corp_code]?.data?.[key] ?? null], exact: [textValue(basic.value[company.corp_code]?.data, key)] }));
}
function trendPoint(company: Company, target: number): TrendPoint | undefined { return trends.value[company.corp_code]?.data?.find(point => point.year === target); }
function trendSeries(key: MetricKey) {
	return selected.value.map((company, index) => ({ label: company.corp_name, color: colors[index]!, values: trendYears.value.map(y => trendPoint(company, y)?.[key] ?? null), exact: trendYears.value.map(y => textValue(trendPoint(company, y), key)) }));
}
</script>

<template>
	<div class="comparison-view">
		<div class="page-heading"><div><div class="eyebrow"><span></span> COMPARISON</div><h1>기업 비교</h1><p>같은 기준의 재무 실적과 흐름을 나란히 살펴보세요.</p></div><span class="heading-badge">Open DART 제공</span></div>
		<section class="panel compare-setup" aria-labelledby="compare-setup-title">
			<div class="panel-heading"><div><h2 id="compare-setup-title">비교 대상과 기준</h2><p>기업을 2~3개 선택하고 사업보고서 기준으로 비교합니다.</p></div><span class="subtle-badge">{{ selected.length }} / 3</span></div>
			<div class="compare-search"><label for="compare-company-search">기업 추가</label><CompanySearch v-if="!restoringSelection" id="compare-company" @select="add" /><span v-else role="status">비교 기업을 불러오는 중입니다.</span><p role="status">{{ selectionNotice || '기업명 또는 종목코드로 검색해 추가하세요.' }}</p></div>
			<ul class="compare-selected" aria-label="선택한 기업"><li v-for="(company, index) in selected" :key="company.corp_code"><span class="company-dot" :style="{ background: colors[index] }"></span><span><strong>{{ company.corp_name }}</strong><small>{{ company.stock_code || company.corp_code }}</small></span><button type="button" :aria-label="`${company.corp_name} 제거`" @click="remove(company.corp_code)">×</button></li><li v-if="!selected.length" class="compare-placeholder">비교할 기업을 선택해 주세요.</li></ul>
			<div class="compare-controls"><label>사업연도<select v-model="year" :disabled="restoringSelection"><option v-for="item in years.filter(value => comparisonMode === 'annual' || Number(value) >= 2017)" :key="item" :value="item">{{ item }}년</option></select></label><label>재무제표<select v-model="scope" :disabled="restoringSelection"><option value="CFS">연결재무제표</option><option value="OFS">별도재무제표</option></select></label><button v-if="comparisonMode === 'annual'" class="compare-button" type="button" :disabled="restoringSelection || !canCompare(selected) || busy" @click="compare">비교하기</button></div>
			<p class="compare-hint">조건이나 기업을 변경하면 기존 결과가 지워집니다. 연결 자료가 없어도 별도 자료로 자동 전환하지 않습니다.</p>
			<ComparisonPresets :user-id="userId" :conditions="lastCompared" @load="loadPreset" @login="$emit('login')" />
		</section>
		<div class="statement-tabs" aria-label="비교 기간"><button type="button" :disabled="restoringSelection" :class="{ active: comparisonMode === 'annual' }" :aria-pressed="comparisonMode === 'annual'" @click="comparisonMode = 'annual'">연간</button><button type="button" :disabled="restoringSelection" :class="{ active: comparisonMode === 'quarter' }" :aria-pressed="comparisonMode === 'quarter'" @click="comparisonMode = 'quarter'">분기</button></div><QuarterlyPanel v-if="comparisonMode === 'quarter'" :companies="selected" :scope="scope" :initial-basis="quarterBasis" :initial-metric="quarterMetric" :end-year="year" comparison @conditions="(basis, metric) => { quarterBasis = basis; quarterMetric = metric; }" /><template v-else><section class="panel compare-section" aria-labelledby="comparison-title"><div class="panel-heading"><div><h2 id="comparison-title">주요 재무지표 비교</h2><p>{{ year }}년 · 사업보고서 · {{ scope === 'CFS' ? '연결' : '별도' }}</p></div></div>
			<button v-if="basicHasData" type="button" class="compare-button secondary comparison-export" :disabled="busy" @click="exportComparison(false)">CSV 다운로드</button><p v-if="exportError" role="alert">{{ exportError }}</p>
			<p v-if="!basicStarted" class="compare-empty">기업과 기준을 선택한 후 비교하기를 눌러주세요.</p>
			<template v-else><p class="compare-progress" role="status">{{ progress(basic) }}</p><ul class="compare-status"><li v-for="(company, index) in selected" :key="company.corp_code"><span class="company-dot" :style="{ background: colors[index] }"></span>{{ company.corp_name }} <strong>{{ status(basic[company.corp_code]) }}</strong></li></ul>
				<div v-if="basicHasData" class="comparison-charts"><FinancialChart v-for="key in metricKeys" :key="key" :title="metricLabels[key]" :unit="key === 'margin' ? '%' : '억원 · 그래프 근삿값'" kind="bar" :labels="[`${year}년`]" :series="basicSeries(key)" /></div>
				<div v-if="basicHasData" class="statement-scroll" tabindex="0" aria-label="기업별 재무지표 표 가로 스크롤"><table><caption>기업별 원문 금액 · —는 표시할 값 없음</caption><thead><tr><th scope="col">기업</th><th v-for="key in metricKeys" :key="key" scope="col">{{ metricLabels[key] }}</th></tr></thead><tbody><tr v-for="company in selected" :key="company.corp_code"><th scope="row">{{ company.corp_name }}</th><td v-for="key in metricKeys" :key="key">{{ textValue(basic[company.corp_code]?.data, key) }}</td></tr></tbody></table></div>
			</template>
		</section>
		<section class="panel compare-section" aria-labelledby="trend-comparison-title"><div class="panel-heading"><div><h2 id="trend-comparison-title">최근 5년 재무 추이 비교</h2><p>최근 완료된 5개 사업연도 · 사업보고서 · {{ scope === 'CFS' ? '연결' : '별도' }}</p></div><button class="compare-button secondary" type="button" :disabled="!canCompare(selected) || busy" @click="compareTrends">추이 조회</button></div>
			<button v-if="trendsHaveData" type="button" class="compare-button secondary comparison-export" :disabled="busy" @click="exportComparison(true)">CSV 다운로드</button>
			<p v-if="!trendsStarted" class="compare-empty">추이 조회를 누르면 기업별 연간 자료를 순서대로 불러옵니다.</p>
			<template v-else><p class="compare-progress" role="status">{{ progress(trends) }}</p><ul class="compare-status"><li v-for="(company, index) in selected" :key="company.corp_code"><span class="company-dot" :style="{ background: colors[index] }"></span>{{ company.corp_name }} <strong>{{ status(trends[company.corp_code]) }}</strong></li></ul>
				<div v-if="trendsHaveData" class="comparison-charts"><FinancialChart v-for="key in metricKeys" :key="key" :title="metricLabels[key]" :unit="key === 'margin' ? '%' : '억원 · 그래프 근삿값'" kind="line" :labels="trendYears.map(y => `${y}년`)" :series="trendSeries(key)" /></div>
				<div v-if="trendsHaveData" class="statement-scroll" tabindex="0" aria-label="기업별 연간 재무 추이 표 가로 스크롤"><table><caption>기업별 연간 원문 금액 · —는 표시할 값 없음</caption><thead><tr><th scope="col">기업 · 사업연도</th><th v-for="key in metricKeys" :key="key" scope="col">{{ metricLabels[key] }}</th></tr></thead><tbody><template v-for="company in selected" :key="company.corp_code"><tr v-for="y in trendYears" :key="y"><th scope="row">{{ company.corp_name }} · {{ y }}년</th><td v-for="key in metricKeys" :key="key">{{ textValue(trendPoint(company, y), key) }}</td></tr></template></tbody></table></div>
			</template>
		</section>
		</template><p v-if="currencyOmitted && comparisonMode === 'annual'" class="compare-hint">원화가 아니거나 통화를 확인할 수 없는 금액과 해당 영업이익률은 제외했습니다.</p><p class="data-note">출처: 금융감독원 Open DART · 원문 공시 기준이며 투자 판단은 이용자의 책임입니다.</p>
	</div>
</template>

<style scoped>
.comparison-export { margin-top: 12px; }
</style>
