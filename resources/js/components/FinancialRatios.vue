<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { calculateRatios, createAnnualLoader, type AnnualResult, type AnnualYear, type RatioKey } from '../financialRatios';
import FinancialChart from './FinancialChart.vue';
import MetricCard from './MetricCard.vue';
import type { TrendYear } from '../financialTrends';

const props = defineProps<{ corpCode: string; year: string; scope: string; report: string; financials: AnnualResult | null; financeLoading: boolean; trendLoading: boolean; trends: TrendYear[] | null; trendError: string }>();
const emit = defineEmits<{ retry: [] }>();
const state = ref<{ loading: boolean; years: AnnualYear[] }>({ loading: false, years: [] });
const loader = createAnnualLoader(value => { state.value = value; });
watch([() => props.corpCode, () => props.year, () => props.scope, () => props.report, () => props.financials, () => props.financeLoading, () => props.trendLoading, () => props.trends, () => props.trendError], () => {
    loader.cancel();
    state.value = { loading: true, years: [] };
    if (props.financeLoading || props.trendLoading) return;
    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
    if (!base) { state.value = { loading: false, years: [{ year: Number(props.year), status: 'error', data: null, stale: false }] }; return; }
    const shared: AnnualYear[] = (props.trends ?? []).map(item => ({ year: item.year, status: item.error ? 'error' : item.data?.length ? 'ok' : 'empty', data: item.data, stale: item.meta.stale }));
    if (props.trendError && !shared.length) shared.push({ year: Number(props.year), status: 'error', data: null, stale: false });
    void loader.load(base, props.corpCode, Number(props.year), props.scope, props.report === '11011' ? props.financials : null, fetch, shared);
}, { immediate: true });
onBeforeUnmount(loader.cancel);

const definitions: { key: RatioKey; label: string; formula: string; color: string }[] = [
    { key: 'roe', label: 'ROE', formula: '전체 당기순이익 ÷ 평균 자본총계', color: '#315c89' },
    { key: 'roa', label: 'ROA', formula: '전체 당기순이익 ÷ 평균 자산총계', color: '#83b4b2' },
    { key: 'netMargin', label: '순이익률', formula: '전체 당기순이익 ÷ 매출액', color: '#b38b62' },
    { key: 'debtRatio', label: '부채비율', formula: '부채총계 ÷ 자본총계', color: '#547da9' },
    { key: 'currentRatio', label: '유동비율', formula: '유동자산 ÷ 유동부채', color: '#83b4b2' },
    { key: 'revenueGrowth', label: '매출액 증가율', formula: '(당해 매출액 − 전년 매출액) ÷ 전년 매출액', color: '#315c89' },
    { key: 'operatingGrowth', label: '영업이익 증가율', formula: '(당해 영업이익 − 전년 영업이익) ÷ 전년 영업이익', color: '#83b4b2' },
    { key: 'profitGrowth', label: '당기순이익 증가율', formula: '(당해 전체 당기순이익 − 전년 전체 당기순이익) ÷ 전년 전체 당기순이익', color: '#b38b62' },
];
const points = computed(() => calculateRatios(state.value.years, Number(props.year)));
const latest = computed(() => points.value.at(-1));
const hasValues = computed(() => points.value.some(point => Object.values(point.values).some(value => value !== '—')));
const failedYears = computed(() => state.value.years.filter(item => item.status === 'error').map(item => item.year));
const stale = computed(() => state.value.years.some(item => item.stale));
const labels = computed(() => points.value.map(point => `${point.year}년`));
function series(keys: RatioKey[]) {
    return keys.map(key => {
        const definition = definitions.find(item => item.key === key)!;
        const exact = points.value.map(point => point.values[key]);
        return { label: definition.label, color: definition.color, exact, values: exact.map(value => {
            if (value === '—') return null;
            const number = Number(value.slice(0, -1));
            return Number.isFinite(number) ? number : null;
        }) };
    });
}
</script>

<template>
    <section class="ratios-section" aria-labelledby="ratios-title">
        <div class="section-heading"><div><h2 id="ratios-title">재무비율 분석</h2><p>{{ year }}년 사업보고서 기준 · {{ scope === 'CFS' ? '연결' : '별도' }} · 비율은 연간 기준으로 계산합니다.</p></div></div>
        <p v-if="state.loading" class="panel financial-message" role="status">연간 재무비율을 계산하는 중입니다.</p>
        <template v-else>
            <p v-if="failedYears.length" class="panel financial-message" role="alert">{{ failedYears.join(', ') }}년 연간 자료를 불러오지 못했습니다. 해당 연도와 전년 비교가 필요한 일부 지표는 표시되지 않습니다. <button type="button" class="retry-button" @click="emit('retry')">다시 시도</button></p>
            <p v-if="stale" class="financial-message stale-label">이전 저장 자료가 포함되어 있습니다.</p>
            <p v-if="!hasValues && !failedYears.length" class="panel financial-message" role="status">계산할 수 있는 연간 재무자료가 없습니다.</p>
            <template v-else>
                <div class="metrics-grid ratios-cards" aria-label="선택 사업연도 재무비율"><MetricCard v-for="item in definitions" :key="item.key" :label="item.label" icon="chart" :value="latest?.values[item.key] ?? '—'" :description="item.formula" /></div>
                <section class="panel ratios-trends" aria-labelledby="ratio-trend-title"><div class="panel-heading"><div><h2 id="ratio-trend-title">최근 5개 사업연도 재무비율 추이</h2><p>선택 사업연도까지 · 차트는 근삿값이며 표와 툴팁은 소수 둘째 자리 기준입니다.</p></div></div>
                    <div v-if="hasValues" class="ratios-charts"><FinancialChart title="수익성" unit="%" kind="line" :labels="labels" :series="series(['roe', 'roa', 'netMargin'])" /><FinancialChart title="안정성" unit="%" kind="line" :labels="labels" :series="series(['debtRatio', 'currentRatio'])" /><FinancialChart title="성장성" unit="%" kind="line" :labels="labels" :series="series(['revenueGrowth', 'operatingGrowth', 'profitGrowth'])" /></div>
                    <div class="statement-scroll" tabindex="0" aria-label="재무비율 추이 표 가로 스크롤"><table><caption>연간 재무비율 · 계산할 수 없는 값은 —</caption><thead><tr><th scope="col">사업연도</th><th v-for="item in definitions" :key="item.key" scope="col">{{ item.label }}</th></tr></thead><tbody><tr v-for="point in points" :key="point.year"><th scope="row">{{ point.year }}년</th><td v-for="item in definitions" :key="item.key">{{ point.values[item.key] }}</td></tr></tbody></table></div>
                </section>
            </template>
            <details class="panel ratio-method"><summary>지표 계산식과 데이터 기준</summary><p>모든 비율은 사업보고서의 연간 재무제표와 동일한 연결·별도 기준을 사용합니다. 연결 순이익은 비지배지분을 포함한 전체 당기순이익이며 자본총계도 전체 기준입니다. 평균은 전년 말과 당해 말의 산술평균입니다.</p><ul><li v-for="item in definitions" :key="item.key"><strong>{{ item.label }}</strong>: {{ item.formula }} × 100</li></ul><p>자료가 없거나 통화가 다르고, 분모가 0 이하인 경우 표시하지 않습니다. 증가율은 전년 실적이 0 이하이면 계산하지 않습니다. 연간 자료가 없는 2014년 이전은 비교에서 제외됩니다.</p></details>
        </template>
    </section>
</template>
