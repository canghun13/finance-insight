<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Company } from '../company';
import { metricAmount, operatingMargin, selectMetric } from '../financialMetrics';
import { buildTrendPoints, type TrendYear } from '../financialTrends';
import { csvId, csvNumber, downloadCsv } from '../csvExport';
import MetricCard from './MetricCard.vue';
import FinancialChart from './FinancialChart.vue';
import QuarterlyPanel from './QuarterlyPanel.vue';
import FinancialRatios from './FinancialRatios.vue';
import RecentDisclosures from './RecentDisclosures.vue';

type Meta = { fetched_at: string; stale: boolean };
type Profile = { corp_name: string; corp_name_eng: string | null; ceo_nm: string | null; corp_cls: string | null; adres: string | null; hm_url: string | null; induty_code: string | null; est_dt: string | null; acc_mt: string | null };
type Row = { rcept_no: string | null; sj_div: string; account_id: string | null; account_nm: string; account_detail: string | null; thstrm_nm: string | null; thstrm_amount: string | null; thstrm_add_amount: string | null; frmtrm_nm: string | null; frmtrm_amount: string | null; frmtrm_q_nm: string | null; frmtrm_q_amount: string | null; frmtrm_add_amount: string | null; bfefrmtrm_nm: string | null; bfefrmtrm_amount: string | null; ord: string | null; currency: string | null };
type Result<T> = { data: T | null; meta: Meta };
const props = defineProps<{ selectedCompany: Company | null; authenticated: boolean; authChecking: boolean; watchLoaded: boolean; watchLoading: boolean; watched: boolean; watchPending: boolean; watchError: string }>();
defineEmits<{ disclosures: []; 'watch-toggle': []; 'watch-retry': []; login: [] }>();
const currentYear = new Date().getFullYear();
const year = ref(String(currentYear - 1));
const report = ref('11011');
const scope = ref('CFS');
const profile = ref<Result<Profile> | null>(null);
const detailCompany = ref<Company | null>(null);
const financials = ref<Result<Row[]> | null>(null);
const profileLoading = ref(false), financeLoading = ref(false);
const profileError = ref(''), financeError = ref('');
const profileAttempt = ref(0), financeAttempt = ref(0);
const trendAttempt = ref(0), trends = ref<TrendYear[] | null>(null), trendLoading = ref(false), trendError = ref('');
const trendMode = ref<'annual' | 'quarter'>('annual');
const currentTab = ref('BS');
const exportError = ref('');
function exportStatements() {
    if (!props.selectedCompany || !financials.value?.data?.length) return;
    try {
        const company = props.selectedCompany;
        downloadCsv(`statements-${company.corp_code}-${year.value}`, [
            ['기업명', '종목코드', '고유번호', '사업연도', '보고서', '재무제표', '접수번호', '재무제표 종류', '계정 ID', '계정명', '상세', '통화', '금액 단위', '당기명', '당기', '당기 누적', '전기명', '전기', '전기 분기명', '전기 3개월', '전기 누적', '전전기명', '전전기', '정렬순서'],
            ...financials.value.data.map(row => [detailCompany.value?.corp_name ?? company.corp_name, csvId(detailCompany.value?.stock_code ?? company.stock_code), csvId(company.corp_code), year.value, ({ '11011': '사업보고서 (11011)', '11012': '반기보고서 (11012)', '11013': '1분기보고서 (11013)', '11014': '3분기보고서 (11014)' } as Record<string, string>)[report.value] ?? report.value, scope.value, csvId(row.rcept_no), row.sj_div, row.account_id, row.account_nm, row.account_detail, row.currency, '원문 통화 단위', row.thstrm_nm, csvNumber(row.thstrm_amount), csvNumber(row.thstrm_add_amount), row.frmtrm_nm, csvNumber(row.frmtrm_amount), row.frmtrm_q_nm, csvNumber(row.frmtrm_q_amount), csvNumber(row.frmtrm_add_amount), row.bfefrmtrm_nm, csvNumber(row.bfefrmtrm_amount), csvNumber(row.ord)]),
        ]); exportError.value = '';
    } catch { exportError.value = 'CSV 파일을 만들지 못했습니다.'; }
}
function exportTrends() {
    if (!props.selectedCompany || !hasTrend.value) return;
    try { const c = props.selectedCompany; downloadCsv(`trends-${c.corp_code}`, [['기업명', '종목코드', '고유번호', '사업연도', '보고서', '재무제표', '통화', '금액 단위', '매출액', '영업이익', '당기순이익', '영업이익률(%)'], ...points.value.map(p => [detailCompany.value?.corp_name ?? c.corp_name, csvId(detailCompany.value?.stock_code ?? c.stock_code), csvId(c.corp_code), p.year, '사업보고서 (11011)', scope.value, 'KRW', '원문 통화 단위', csvNumber(p.revenueRaw), csvNumber(p.operatingRaw), csvNumber(p.profitRaw), csvNumber(p.marginText === '—' ? null : p.marginText.slice(0, -1))])]); exportError.value = ''; }
    catch { exportError.value = 'CSV 파일을 만들지 못했습니다.'; }
}
let profileAbort: AbortController | undefined, financeAbort: AbortController | undefined;
let profileSequence = 0, financeSequence = 0;
let trendAbort: AbortController | undefined, trendSequence = 0;
let restoring = false;
const tabs = [{ id: 'BS', label: '재무상태표' }, { id: 'IS', label: '손익계산서' }, { id: 'CIS', label: '포괄손익계산서' }, { id: 'CF', label: '현금흐름표' }, { id: 'SCE', label: '자본변동표' }];
const years = Array.from({ length: currentYear - 2014 }, (_, i) => String(currentYear - i));

function restoreConditions() {
    const params = new URL(window.location.href).searchParams;
    restoring = true;
    const requestedYear = params.get('year');
    year.value = requestedYear && years.includes(requestedYear) ? requestedYear : String(currentYear - 1);
    const requestedReport = params.get('report');
    report.value = requestedReport && ['11011', '11012', '11013', '11014'].includes(requestedReport) ? requestedReport : '11011';
    const requestedScope = params.get('scope');
    scope.value = requestedScope === 'OFS' ? 'OFS' : 'CFS';
    restoring = false;
}
function saveConditions() {
    if (restoring || !props.selectedCompany) return;
    const url = new URL(window.location.href);
    url.searchParams.set('year', year.value);
    url.searchParams.set('report', report.value);
    url.searchParams.set('scope', scope.value);
    history.replaceState({}, '', url);
}
restoreConditions();
onMounted(() => window.addEventListener('popstate', restoreConditions));
onBeforeUnmount(() => { window.removeEventListener('popstate', restoreConditions); profileSequence++; financeSequence++; trendSequence++; profileAbort?.abort(); financeAbort?.abort(); trendAbort?.abort(); });

function apiUrl(path: string): URL {
    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
    if (!base) throw new Error('Missing base URL');
    return new URL(path, base);
}
async function get<T>(url: URL, signal: AbortSignal): Promise<T> {
    const response = await fetch(url, { signal, headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error('Request failed');
    return await response.json() as T;
}
watch([() => props.selectedCompany?.corp_code, profileAttempt], async ([code]) => {
    const sequence = ++profileSequence;
    profileAbort?.abort(); profile.value = null; detailCompany.value = null; profileError.value = '';
    if (!code) { profileLoading.value = false; return; }
    profileAbort = new AbortController(); profileLoading.value = true;
    try {
        const result = await get<Result<Profile> & { company: Company }>(apiUrl(`api/companies/${encodeURIComponent(code)}`), profileAbort.signal);
        if (sequence === profileSequence) { profile.value = result; detailCompany.value = result.company; }
    } catch {
        if (sequence === profileSequence) profileError.value = '기업 정보를 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } finally { if (sequence === profileSequence) profileLoading.value = false; }
}, { immediate: true });

watch([() => props.selectedCompany?.corp_code, scope, year, report, trendAttempt], async ([code]) => {
    const sequence = ++trendSequence;
    trendAbort?.abort(); trends.value = null; trendError.value = '';
    if (!code) { trendLoading.value = false; return; }
    trendAbort = new AbortController(); trendLoading.value = true;
    try {
        const url = apiUrl(`api/companies/${encodeURIComponent(code)}/financial-trends`);
        url.searchParams.set('scope', scope.value);
        url.searchParams.set('include_bs', '1');
        if (report.value === '11011') url.searchParams.set('exclude_year', year.value);
        const result = await get<{ data: TrendYear[] }>(url, trendAbort.signal);
        if (sequence === trendSequence) trends.value = result.data;
    } catch {
        if (sequence === trendSequence) trendError.value = '재무 추이를 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } finally { if (sequence === trendSequence) trendLoading.value = false; }
}, { immediate: true });

const sharedTrends = computed<TrendYear[]>(() => {
    const result = [...(trends.value ?? [])];
    const selectedYear = Number(year.value);
    if (report.value === '11011' && selectedYear >= currentYear - 5 && selectedYear < currentYear && !financeLoading.value) {
        if (financials.value) result.push({ year: selectedYear, ...financials.value });
        else if (financeError.value) result.push({ year: selectedYear, data: null, meta: { fetched_at: '', stale: false }, error: { code: 'request_failed' } });
    }
    return result.sort((a, b) => a.year - b.year);
});
const points = computed(() => buildTrendPoints(sharedTrends.value));
const failedTrendYears = computed(() => sharedTrends.value.filter(item => item.error).map(item => item.year));
const hasTrend = computed(() => points.value.some(point => [point.revenue, point.operating, point.profit, point.margin].some(value => value !== null)));
const trendLabels = computed(() => points.value.map(point => `${point.year}년`));
const revenueSeries = computed(() => [{ label: '매출액', values: points.value.map(p => p.revenue), exact: points.value.map(p => p.revenueText), color: '#547da9' }]);
const profitSeries = computed(() => [{ label: '영업이익', values: points.value.map(p => p.operating), exact: points.value.map(p => p.operatingText), color: '#315c89' }, { label: '당기순이익', values: points.value.map(p => p.profit), exact: points.value.map(p => p.profitText), color: '#83b4b2' }]);
const marginSeries = computed(() => [{ label: '영업이익률', values: points.value.map(p => p.margin), exact: points.value.map(p => p.marginText), color: '#567baa' }]);
watch([() => props.selectedCompany?.corp_code, year, report, scope, financeAttempt], async ([code]) => {
    const sequence = ++financeSequence;
    financeAbort?.abort(); financials.value = null; financeError.value = ''; currentTab.value = 'BS';
    if (!code) { financeLoading.value = false; return; }
    saveConditions();
    financeAbort = new AbortController(); financeLoading.value = true;
    try {
        const url = apiUrl(`api/companies/${encodeURIComponent(code)}/financial-statements`);
        url.searchParams.set('year', year.value); url.searchParams.set('report', report.value); url.searchParams.set('scope', scope.value);
        const result = await get<Result<Row[]>>(url, financeAbort.signal);
        if (sequence === financeSequence) {
            financials.value = result;
            currentTab.value = tabs.find(tab => result.data?.some(row => row.sj_div === tab.id))?.id ?? 'BS';
        }
    } catch {
        if (sequence === financeSequence) financeError.value = '재무제표를 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } finally { if (sequence === financeSequence) financeLoading.value = false; }
}, { immediate: true });

const rows = computed(() => financials.value?.data ?? []);
const visibleRows = computed(() => rows.value.filter(row => row.sj_div === currentTab.value));
const quarterly = computed(() => report.value !== '11011');
const showCumulative = computed(() => quarterly.value && ['IS', 'CIS'].includes(currentTab.value));
function formatAmount(value: string | null | undefined): string {
    if (!value) return '—';
    const normalized = value.replaceAll(',', '');
    if (!/^-?\d+(\.\d+)?$/.test(normalized)) return value;
    const [integer, decimal] = normalized.split('.');
    return (integer ?? '').replace(/\B(?=(\d{3})+(?!\d))/g, ',') + (decimal !== undefined ? `.${decimal}` : '');
}
const metrics = computed(() => {
    const revenue = selectMetric(rows.value, 'revenue', quarterly.value);
    const operating = selectMetric(rows.value, 'operating', quarterly.value);
    const profit = selectMetric(rows.value, 'profit', quarterly.value);
    return [
        { label: '매출액', icon: 'chart' as const, value: metricAmount(revenue, quarterly.value) },
        { label: '영업이익', icon: 'layers' as const, value: metricAmount(operating, quarterly.value) },
        { label: '당기순이익', icon: 'compare' as const, value: metricAmount(profit, quarterly.value) },
        { label: '영업이익률', icon: 'dashboard' as const, value: operatingMargin(revenue, operating, quarterly.value) },
    ];
});
const name = computed(() => profile.value?.data?.corp_name ?? detailCompany.value?.corp_name ?? props.selectedCompany?.corp_name ?? '기업을 선택해 주세요');
function timestamp(meta: Meta): string { return new Date(meta.fetched_at).toLocaleString('ko-KR'); }
function establishmentDate(value: string | null): string { return value && /^\d{8}$/.test(value) ? `${value.slice(0, 4)}.${value.slice(4, 6)}.${value.slice(6, 8)}` : '—'; }
function website(url: string | null | undefined): string | null {
    if (!url) return null;
    try { const parsed = new URL(url); return ['http:', 'https:'].includes(parsed.protocol) ? parsed.href : null; } catch { return null; }
}
</script>

<template>
    <div class="dashboard">
        <div class="page-heading"><div><div class="eyebrow"><span></span> OVERVIEW</div><h1>대시보드</h1><p>기업의 재무 흐름을 한눈에 살펴보세요.</p></div><span class="heading-badge">Open DART 제공</span></div>
        <section class="welcome-panel detail-welcome" aria-labelledby="company-title">
            <div class="welcome-copy"><span class="welcome-tag">FINANCE INSIGHT</span><h2 id="company-title">{{ name }}</h2><p v-if="selectedCompany">{{ detailCompany?.stock_code || selectedCompany.stock_code || selectedCompany.corp_code }}</p><p v-else>상단에서 기업명 또는 종목코드를 검색해 주세요.</p>
                <div v-if="selectedCompany" class="watch-action"><button v-if="!authenticated && !authChecking" type="button" class="watch-toggle" @click="$emit('login')">☆ 관심기업 등록 · 로그인</button><button v-else type="button" class="watch-toggle" :disabled="authChecking || !watchLoaded || watchLoading || watchPending" :aria-pressed="watched" @click="$emit('watch-toggle')">{{ watchPending ? '처리 중…' : watchLoading || authChecking ? '확인 중…' : watched ? '★ 관심기업 해제' : '☆ 관심기업 등록' }}</button><p v-if="watchError" class="watch-action-error" role="alert">{{ watchError }} <button type="button" class="retry-light" @click="$emit('watch-retry')">다시 불러오기</button></p></div>
                <p v-if="profileLoading" class="welcome-hint" role="status">기업 정보를 불러오는 중입니다.</p><p v-else-if="profileError" class="welcome-hint" role="alert">{{ profileError }} <button type="button" class="retry-light" @click="profileAttempt++">다시 시도</button></p><p v-else-if="selectedCompany && profile && !profile.data" class="welcome-hint" role="status">기업개황 자료가 없습니다.</p>
                <p v-if="profile?.meta" class="welcome-hint">{{ profile.meta.stale ? '이전 저장 자료 · ' : '' }}조회 {{ timestamp(profile.meta) }}</p>
            </div>
            <dl v-if="profile?.data" class="company-facts"><div><dt>대표자</dt><dd>{{ profile.data.ceo_nm || '—' }}</dd></div><div><dt>업종코드</dt><dd>{{ profile.data.induty_code || '—' }}</dd></div><div><dt>설립일</dt><dd>{{ establishmentDate(profile.data.est_dt) }}</dd></div><div><dt>결산월</dt><dd>{{ profile.data.acc_mt ? profile.data.acc_mt + '월' : '—' }}</dd></div><div><dt>주소</dt><dd>{{ profile.data.adres || '—' }}</dd></div><div v-if="website(profile.data.hm_url)"><dt>홈페이지</dt><dd><a :href="website(profile.data.hm_url) ?? undefined" target="_blank" rel="noopener noreferrer">방문하기 ↗</a></dd></div></dl>
        </section>
        <template v-if="selectedCompany">
            <section class="financial-controls panel" aria-labelledby="financial-title"><div class="panel-heading"><div><h2 id="financial-title">재무제표 조회</h2><p>공시 보고서 기준으로 조회합니다.</p></div></div><div class="control-grid"><label>사업연도<select v-model="year"><option v-for="item in years" :key="item" :value="item">{{ item }}년</option></select></label><label>보고서<select v-model="report"><option value="11011">사업보고서</option><option value="11013">1분기보고서</option><option value="11012">반기보고서</option><option value="11014">3분기보고서</option></select></label><label>재무제표<select v-model="scope"><option value="CFS">연결재무제표</option><option value="OFS">별도재무제표</option></select></label></div></section>
            <div class="section-heading"><div><h2>주요 재무지표</h2><p>명확히 식별되는 계정만 표시합니다. {{ quarterly ? '분·반기 손익은 누적 기준입니다.' : '' }}</p></div><span class="section-meta">{{ scope === 'CFS' ? '연결' : '별도' }} · {{ year }}년</span></div>
            <section class="metrics-grid" aria-label="주요 재무지표"><MetricCard v-for="item in metrics" :key="item.label" v-bind="item" :description="item.label === '영업이익률' ? '영업이익 ÷ 매출액' : '공시 원문 통화 기준'" /></section>
            <FinancialRatios :corp-code="selectedCompany.corp_code" :year="year" :scope="scope" :report="report" :financials="financials" :finance-loading="financeLoading" :trend-loading="trendLoading" :trends="sharedTrends" :trend-error="trendError" @retry="trendAttempt++; financeAttempt++" />
            <div class="statement-tabs" aria-label="재무 추이 기간"><button type="button" :class="{ active: trendMode === 'annual' }" :aria-pressed="trendMode === 'annual'" @click="trendMode = 'annual'">연간</button><button type="button" :class="{ active: trendMode === 'quarter' }" :aria-pressed="trendMode === 'quarter'" @click="trendMode = 'quarter'">분기</button></div><QuarterlyPanel v-if="trendMode === 'quarter'" :companies="[selectedCompany]" :scope="scope" /><section v-else class="panel trends-panel" aria-labelledby="trends-title"><div class="panel-heading"><div><h2 id="trends-title">연간 재무 추이</h2><p>최근 5개 사업연도 · 사업보고서 · {{ scope === 'CFS' ? '연결' : '별도' }}</p></div><span class="subtle-badge">Open DART</span></div><div class="panel-actions"><button type="button" class="compare-button secondary" :disabled="trendLoading || !hasTrend" @click="exportTrends">재무 추이 CSV 다운로드</button></div>
                <p v-if="trendLoading" class="financial-message" role="status">연간 재무 추이를 불러오는 중입니다.</p>
                <p v-else-if="trendError" class="financial-message" role="alert">{{ trendError }} <button type="button" class="retry-button" @click="trendAttempt++">다시 시도</button></p>
                <template v-else><p v-if="failedTrendYears.length" class="financial-message" role="alert">{{ failedTrendYears.join(', ') }}년 자료를 조회하지 못했습니다. <button type="button" class="retry-button" @click="trendAttempt++; financeAttempt++">다시 시도</button></p><p v-if="!hasTrend && !failedTrendYears.length" class="financial-message" role="status">표시할 연간 재무 추이가 없습니다. 공시되지 않았거나 식별 가능한 자료가 없을 수 있습니다.</p><p v-if="sharedTrends.some(item => item.meta.stale)" class="financial-message stale-label">일부 연도에 이전 저장 자료가 포함되어 있습니다.</p><p v-if="points.some(point => point.omittedCurrency)" class="financial-message">원화가 아닌 금액 또는 통화가 확인되지 않은 금액은 차트와 표에서 제외했습니다.</p>
                    <div class="trends-grid"><FinancialChart title="매출액" unit="억원 · 그래프 근삿값" kind="bar" :labels="trendLabels" :series="revenueSeries" /><FinancialChart title="이익 비교" unit="억원 · 그래프 근삿값" kind="bar" :labels="trendLabels" :series="profitSeries" /><FinancialChart title="영업이익률" unit="%" kind="line" :labels="trendLabels" :series="marginSeries" /></div>
                    <div class="statement-scroll" tabindex="0" aria-label="연간 재무 추이 표 가로 스크롤"><table><caption>연간 재무 추이 원문 금액 · —는 자료 없음</caption><thead><tr><th scope="col">사업연도</th><th scope="col">매출액</th><th scope="col">영업이익</th><th scope="col">당기순이익</th><th scope="col">영업이익률</th></tr></thead><tbody><tr v-for="point in points" :key="point.year"><th scope="row">{{ point.year }}년</th><td>{{ point.revenueText }}</td><td>{{ point.operatingText }}</td><td>{{ point.profitText }}</td><td>{{ point.marginText }}</td></tr></tbody></table></div>
                </template>
            </section>
            <section class="panel statements-panel" aria-labelledby="statements-title"><div class="panel-heading"><div><h2 id="statements-title">전체 재무제표</h2><p v-if="financials?.meta">조회 {{ timestamp(financials.meta) }}<strong v-if="financials.meta.stale" class="stale-label"> · 이전 저장 자료</strong></p><p v-else>선택한 보고서의 공시 계정입니다.</p></div></div><div class="panel-actions"><button type="button" class="compare-button secondary" :disabled="financeLoading || !rows.length" @click="exportStatements">전체 재무제표 CSV 다운로드</button></div><p v-if="exportError" role="alert">{{ exportError }}</p>
                <p v-if="financeLoading" class="financial-message" role="status">재무제표를 불러오는 중입니다.</p><p v-else-if="financeError" class="financial-message" role="alert">{{ financeError }} <button type="button" class="retry-button" @click="financeAttempt++">다시 시도</button></p><div v-else-if="financials && !rows.length" class="financial-message" role="status">해당 조건의 재무제표가 없습니다.<span v-if="scope === 'CFS'"> 별도재무제표를 선택해 확인해 보세요.</span></div>
                <template v-else-if="rows.length"><div class="statement-tabs" aria-label="재무제표 종류"><button v-for="tab in tabs" :key="tab.id" type="button" :class="{ active: currentTab === tab.id }" :aria-pressed="currentTab === tab.id" @click="currentTab = tab.id">{{ tab.label }}</button></div><div class="statement-scroll" tabindex="0" aria-label="재무제표 표 가로 스크롤"><table><caption>{{ tabs.find(tab => tab.id === currentTab)?.label }} · {{ year }}년 · {{ scope === 'CFS' ? '연결' : '별도' }}</caption><thead><tr><th scope="col">계정과목</th><th scope="col">통화</th><th scope="col">당기{{ showCumulative ? ' 3개월' : '' }}</th><th v-if="showCumulative" scope="col">당기 누적</th><th scope="col">전기{{ showCumulative ? ' 3개월' : '' }}</th><th v-if="showCumulative" scope="col">전기 누적</th></tr></thead><tbody><tr v-for="(row, index) in visibleRows" :key="index"><th scope="row">{{ row.account_nm }}<small v-if="row.account_detail && row.account_detail.trim() !== '-'">{{ row.account_detail }}</small></th><td>{{ row.currency || '—' }}</td><td>{{ formatAmount(row.thstrm_amount) }}</td><td v-if="showCumulative">{{ formatAmount(row.thstrm_add_amount) }}</td><td>{{ formatAmount(showCumulative ? row.frmtrm_q_amount : row.frmtrm_amount) }}</td><td v-if="showCumulative">{{ formatAmount(row.frmtrm_add_amount) }}</td></tr><tr v-if="!visibleRows.length"><td :colspan="showCumulative ? 6 : 4">이 재무제표에 표시할 계정이 없습니다.</td></tr></tbody></table></div></template>
            </section><p class="data-note">출처: 금융감독원 Open DART · 원문 공시 기준이며 투자 판단은 이용자의 책임입니다.</p>
        </template>
        <RecentDisclosures :corp-code="selectedCompany?.corp_code" @more="$emit('disclosures')" />
    </div>
</template>
