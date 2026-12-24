<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import type { Company } from '../company';
import FinancialChart from './FinancialChart.vue';
import { csvId, csvNumber, downloadCsv, type CsvCell } from '../csvExport';
import { comparableForMetric, createQuarterLoader, definitions, exactAmount, exactRatio, metric, periodKey, usable, type Basis, type Metric, type QuarterPoint } from '../quarterlyTrends';

const props = defineProps<{ companies: Company[]; scope: string; comparison?: boolean; initialBasis?: Basis; initialMetric?: Metric; endYear?: string }>();
const emit = defineEmits<{
	conditions: [basis: Basis, metric: Metric];
	ready: [ready: boolean];
}>();
const basis = ref<Basis>(props.initialBasis ?? 'quarter');
const selectedMetric = ref<Metric>(props.initialMetric ?? 'revenue');
watch([basis, selectedMetric], () => emit('conditions', basis.value, selectedMetric.value));
watch(() => [props.initialBasis, props.initialMetric] as const, ([nextBasis, nextMetric]) => {
    basis.value = nextBasis ?? 'quarter'; selectedMetric.value = nextMetric ?? 'revenue';
});
const responses = ref<Record<string, QuarterPoint[]>>({});
const failures = ref<string[]>([]);
const loading = ref(false);
const attempt = ref(0);
let sequence = 0;
const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content ?? '';
const loader = createQuarterLoader((code, data) => {
    if (data) responses.value = { ...responses.value, [code]: data };
    else failures.value = [...failures.value, props.companies.find(c => c.corp_code === code)?.corp_name ?? code];
});
watch([() => props.companies.map(c => c.corp_code).join(','), () => props.scope, () => props.endYear, attempt], async () => {
	const current = ++sequence;
	loader.cancel();

	emit('ready', false);

	responses.value = {};
	failures.value = [];

	if (!props.companies.length || (props.comparison && props.companies.length < 2)) {
		loading.value = false;
		return;
	}

	loading.value = true;

	try {
		await loader.run(
			base,
			props.companies.map(c => c.corp_code),
			props.scope,
			fetch,
			props.endYear
		);
	} finally {
		if (current === sequence) {
			loading.value = false;

			emit('ready',
				failures.value.length === 0 &&
				props.companies.every(company =>
					Array.isArray(responses.value[company.corp_code])
				)
			);
		}
	}
}, { immediate: true });
onBeforeUnmount(() => { sequence++; loader.cancel(); });
const keys = computed(() => [...new Set(Object.values(responses.value).flatMap(rows => rows.map(p => `${p.year}-${p.quarter}`)))].sort((a, b) => a.localeCompare(b)));
const find = (code: string, key: string) => responses.value[code]?.find(p => `${p.year}-${p.quarter}` === key);
const amount = computed(() => definitions.find(d => d[0] === selectedMetric.value)?.[2] === 'amount');
const label = computed(() => definitions.find(d => d[0] === selectedMetric.value)?.[1] ?? '');
const singleCurrency = computed(() => Object.values(responses.value).flat().find(p => usable(p, basis.value, selectedMetric.value) && p.currency)?.currency ?? null);
function display(point: QuarterPoint | undefined): string {
    const value = metric(point, basis.value, selectedMetric.value);
    return amount.value ? exactAmount(value) : exactRatio(value);
}
const excluded = computed(() => props.comparison && keys.value.some(key => {
    const candidates = props.companies.map(c => find(c.corp_code, key)).filter(p => usable(p, basis.value, selectedMetric.value));
    return candidates.length > 0 && (!comparableForMetric(candidates, basis.value, selectedMetric.value, amount.value) || (amount.value && candidates.some(p => p?.currency !== singleCurrency.value)));
}));
const series = computed(() => props.companies.map((company, index) => ({
    label: company.corp_name, color: ['#315c89', '#429591', '#b1774d'][index % 3]!,
    values: keys.value.map(key => {
        const point = find(company.corp_code, key);
        if (!usable(point, basis.value, selectedMetric.value) || (props.comparison && !comparableForMetric(props.companies.map(c => find(c.corp_code, key)), basis.value, selectedMetric.value, amount.value))) return null;
        if (!point) return null;
        const value = metric(point, basis.value, selectedMetric.value);
        if (value === null || (amount.value && (!point.currency || point.currency !== singleCurrency.value))) return null;
        const number = Number(value);
        return Number.isFinite(number)
            ? (amount.value
                ? (singleCurrency.value === 'KRW' ? number / 100000000 : number)
                : number / 100)
            : null;
    }),
    exact: keys.value.map(key => display(find(company.corp_code, key))),
})));
const statusLabels: Record<string, string> = { available: '정상', not_collected: '미수집', period_unverified: '기간 확인 불가', incomplete: '불완전', calculation_unavailable: '계산 불가' };
const hasExport = computed(() => Object.values(responses.value).some(rows => rows.some(point => point.status !== 'not_collected')));
const exportError = ref('');
function exportQuarterly() {
    if (loading.value || !hasExport.value) return;
    try {
        const rows: CsvCell[][] = [['기업명', '종목코드', '고유번호', '사업연도', '분기', '실적 기준', '재무제표', '회계기간', '통화', '수집 상태', '출처', ...definitions.map(item => item[1] + (item[2] === 'ratio' ? '(%)' : ''))]];
        for (const company of props.companies) for (const point of responses.value[company.corp_code] ?? []) {
            if (point.status === 'not_collected') continue;
            const values = definitions.map(([key, , kind]) => {
                const raw = metric(point, basis.value, key);
                if (kind === 'amount') return csvNumber(raw);
                const formatted = exactRatio(raw);
                return csvNumber(formatted === '—' ? null : formatted.slice(0, -1));
            });
            rows.push([company.corp_name, csvId(company.stock_code), csvId(company.corp_code), String(point.year), String(point.quarter),
                basis.value === 'quarter' ? '개별 분기' : '누적', props.scope, periodKey(point, basis.value), point.currency,
                statusLabels[point.status], point.quarter === 4 ? (point.source ? (basis.value === 'quarter' ? '연간-3분기 산출' : '연간 원본') : '출처 확인 불가') : 'DART', ...values]);
        }
        downloadCsv(props.comparison ? 'quarterly-comparison' : 'quarterly-trends', rows);
        exportError.value = '';
    } catch { exportError.value = 'CSV 파일을 만들지 못했습니다.'; }
}
</script>

<template>
    <section class="panel trends-panel" aria-labelledby="quarterly-title">
        <div class="panel-heading"><div><h2 id="quarterly-title">{{ comparison ? '분기 재무 추이 비교' : '분기 재무 추이' }}</h2><p>최근 3개 사업연도 · {{ scope === 'CFS' ? '연결' : '별도' }}</p></div></div>
        <div class="control-grid"><label>실적 기준<select v-model="basis"><option value="quarter">개별 분기</option><option value="cumulative">누적</option></select></label><label>표시 지표<select v-model="selectedMetric"><option v-for="item in definitions" :key="item[0]" :value="item[0]">{{ item[1] }}</option></select></label></div>
        <p class="compare-hint">4분기 개별 실적은 연간과 3분기 누적의 차이이며, 4분기 누적은 연간 원본입니다. ROE·ROA는 누적 기준이며 연율화하지 않습니다. 부채·유동비율은 분기 말 기준입니다.</p>
        <div class="quarterly-export">
            <button type="button" class="compare-button secondary" :disabled="loading || !hasExport" @click="exportQuarterly">분기 CSV 다운로드</button>
            <p v-if="exportError" role="alert">{{ exportError }}</p>
        </div>
        <p v-if="comparison && companies.length < 2" class="financial-message">비교할 기업을 2개 이상 선택해 주세요.</p>
        <p v-if="loading" role="status" class="financial-message">분기 자료를 불러오는 중입니다.</p>
        <p v-if="failures.length" role="alert" class="financial-message">{{ failures.join(', ') }} 조회 실패 <button class="retry-button" @click="attempt++">다시 시도</button></p>
        <p v-if="excluded" class="financial-message">회계기간이나 통화가 다르거나 확인할 수 없는 값은 비교 차트에서 제외합니다. 개별 값은 표에서 확인할 수 있습니다.</p>
        <p v-if="!comparison && amount && companies[0] && responses[companies[0].corp_code]?.some(p => p.currency && p.currency !== singleCurrency)" class="financial-message">통화가 변경된 기간은 차트에서 제외하며 표에서 확인할 수 있습니다.</p>
        <p v-if="!loading && !keys.length && !failures.length" class="financial-message">표시할 분기 자료가 없습니다.</p>
        <p v-if="keys.length && !loading && !series.some(s => s.values.some(v => v !== null))" class="financial-message" role="status">선택한 지표의 차트 자료가 없습니다. 아래 표에서 자료 상태를 확인해 주세요.</p>
        <template v-if="keys.length">
            <FinancialChart :title="label" :unit="amount ? (singleCurrency === 'KRW' ? '억원 · 그래프 근삿값' : (singleCurrency || '통화 미확인') + ' · 근삿값') : '%'" kind="line" :labels="keys.map(k => k.replace('-', '년 ') + '분기')" :series="series" />
            <div class="statement-scroll" tabindex="0" aria-label="분기 재무 데이터 표"><table><caption>회계기간과 원문 금액 · —는 자료 없음</caption><thead><tr><th scope="col">기업</th><th scope="col">사업연도·분기</th><th scope="col">회계기간</th><th scope="col">통화</th><th scope="col">{{ label }}</th><th scope="col">스냅샷·선택 지표</th></tr></thead><tbody><template v-for="company in companies" :key="company.corp_code"><tr v-for="key in keys" :key="key"><th scope="row">{{ company.corp_name }}</th><td>{{ key.replace('-', '년 ') + '분기' }}</td><td>{{ periodKey(find(company.corp_code, key), basis) ?? '확인 불가' }}</td><td>{{ find(company.corp_code, key)?.currency ?? '—' }}</td><td>{{ display(find(company.corp_code, key)) }}</td><td>{{ statusLabels[find(company.corp_code, key)?.status ?? 'not_collected'] }} · {{ usable(find(company.corp_code, key), basis, selectedMetric) ? '지표 표시 가능' : '지표 표시 불가' }}<span v-if="find(company.corp_code, key)?.quarter === 4 && find(company.corp_code, key)?.source"> · {{ basis === 'quarter' ? '산출값' : '연간 원본' }}</span></td></tr></template></tbody></table></div>
        </template>
    </section>
</template>
<style scoped>
.quarterly-export {
	margin: 16px 0;
}
</style>
