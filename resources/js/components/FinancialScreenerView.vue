<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Company } from '../company';
import type { WatchlistCompany } from '../useWatchlist';
import {
	createLoader,
	defaults,
	displayScaled,
	readFilters,
	requestUrl,
	saveFilters,
	screenerFields,
	quarterlyFields,
	type ScreenerFilters,
} from '../financialScreener';

const props = defineProps<{
	authenticated: boolean;
	userId: number | null;
	authChecking: boolean;
	watchedCompanies: WatchlistCompany[];
	watchLoaded: boolean;
	watchLoading: boolean;
	watchPending: string[];
	watchError: string;
}>();

const emit = defineEmits<{
	select: [company: Company];
	login: [];
	toggle: [company: Company, remove: boolean];
	watchRetry: [];
}>();

type Row = Company & {
	currency: string | null;
	collected_at: string;
	complete: boolean;
} & Record<string, string | boolean | null>;

type Result = {
	data: Row[];
	pagination: {
		page: number;
		last_page: number;
		total: number;
	};
	coverage: {
		count: number;
		active_companies: number;
		incomplete: number;
		oldest: string | null;
		newest: string | null;
		latest_run: {
			status: string;
			success: number;
			missing: number;
			failed: number;
		} | null;
	};
};

const filters = ref<ScreenerFilters>(
	readFilters(new URL(window.location.href)),
);

const form = ref({ ...filters.value });
type Preset = { id: number; name: string; version: number; conditions: ScreenerFilters };
const presets = ref<Preset[]>([]);
const presetId = ref('');
const presetName = ref('');
const presetBusy = ref(false);
const presetLoading = ref(false);
const presetStale = ref(true);
const presetError = ref('');
const presetNotice = ref('');
const savePresetOpen = ref(false);
const managePresetOpen = ref(false);
watch(presetId, () => { managePresetOpen.value = false; });
let presetGeneration = 0;
async function presetRequest(path = '', method = 'GET', body?: object) {
	const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
	const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
	if (!base || !token) throw new Error('설정을 확인할 수 없습니다.');
	const response = await fetch(new URL('api/screener-presets' + path, base), {
		method, credentials: 'same-origin', cache: 'no-store',
		headers: { Accept: 'application/json', ...(method !== 'GET' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token } : {}) },
		...(body ? { body: JSON.stringify(body) } : {}),
	});
	const data = await response.json().catch(() => ({}));
	if (!response.ok) throw new Error(data.errors?.name?.[0] || '저장 조건 요청에 실패했습니다.');
	return data;
}
async function reloadPresets() {
	if (!props.userId) return;
	const current = ++presetGeneration;
	presetLoading.value = true;
	try {
		const data = await presetRequest();
		if (current === presetGeneration) { presets.value = data.presets; presetStale.value = false; if (!presets.value.some(p => String(p.id) === presetId.value)) presetId.value = ''; }
	} catch { if (current === presetGeneration) { presetStale.value = true; presetError.value = '저장 조건을 확인하지 못했습니다. 다시 불러와 주세요.'; } }
	finally { if (current === presetGeneration) presetLoading.value = false; }
}
watch(() => props.userId, id => {
	savePresetOpen.value = false;
	managePresetOpen.value = false;
	presetGeneration++; presets.value = []; presetId.value = ''; presetName.value = ''; presetBusy.value = false; presetLoading.value = false; presetStale.value = true; presetError.value = ''; presetNotice.value = '';
	if (id) void reloadPresets();
}, { immediate: true, flush: 'sync' });
async function mutatePreset(action: 'create' | 'rename' | 'overwrite' | 'delete') {
	if (presetBusy.value || presetLoading.value || presetStale.value || !props.authenticated) return;
	const selected = presets.value.find(p => String(p.id) === presetId.value);
	if (action !== 'create' && !selected) return;
	if (action === 'delete' && !window.confirm('선택한 저장 조건을 삭제하시겠습니까?')) return;
	if ((action === 'create' || action === 'overwrite') && (!state.value.data || state.value.loading || state.value.error)) { presetError.value = '조회 결과가 있는 적용 조건만 저장할 수 있습니다.'; return; }
	const name = action === 'rename' ? window.prompt('새 조건 이름', selected?.name) : action === 'create' ? presetName.value : selected?.name;
	if (name === null || name === undefined) return;
	const conditions = action === 'rename' ? selected!.conditions : Object.fromEntries(Object.entries(filters.value).filter(([key]) => key !== 'page'));
	const current = presetGeneration;
	presetBusy.value = true; presetError.value = ''; presetNotice.value = '';
	try {
		await presetRequest(action === 'create' ? '' : '/' + selected!.id, action === 'create' ? 'POST' : action === 'delete' ? 'DELETE' : 'PUT', action === 'delete' ? undefined : { name: name.trim(), conditions });
		if (current === presetGeneration) {
			presetNotice.value = {
				create: '검색 조건을 저장했습니다.',
				rename: '저장 조건 이름을 변경했습니다.',
				overwrite: '저장 조건을 덮어썼습니다.',
				delete: '저장 조건을 삭제했습니다.',
			}[action];
			presetName.value = '';
			if (action === 'create') savePresetOpen.value = false;
			managePresetOpen.value = false;
		}
	} catch (error) { if (current === presetGeneration) { presetError.value = (error instanceof Error ? error.message : '요청에 실패했습니다.') + ' 서버의 저장 조건을 다시 확인합니다.'; presetStale.value = true; } }
	finally { if (current === presetGeneration) { await reloadPresets(); presetBusy.value = false; } }
}
function loadPreset() {
	if (presetLoading.value || presetStale.value) return;
	const preset = presets.value.find(p => String(p.id) === presetId.value);
	if (preset && preset.version === 1) apply({ ...preset.conditions, page: '1' });
	else presetError.value = '지원하지 않는 저장 조건입니다.';
}

const fields = computed(() =>
	form.value.mode === 'quarter' ? quarterlyFields : screenerFields,
);

const resultFields = computed(() =>
	filters.value.mode === 'quarter' ? quarterlyFields : screenerFields,
);

const statusLabels: Record<string, string> = {
	available: '정상',
	incomplete: '불완전',
	period_unverified: '기간 확인 불가',
	calculation_unavailable: '계산 불가',
	not_collected: '미수집',
};

function changeMode() {
	form.value.page = '1';

	if (
		form.value.mode !== 'quarter' &&
		form.value.sort === 'operating_margin'
	) {
		form.value.sort = 'corp_name';
	}
}

const state = ref<{
	loading: boolean;
	data: Result | null;
	error: boolean;
}>({
	loading: false,
	data: null,
	error: false,
});

const exporting = ref(false);
const exportError = ref('');

let exportController: AbortController | undefined;

function cancelExport() {
	exportController?.abort();
	exportController = undefined;
	exporting.value = false;
	exportError.value = '';
}

async function exportResults() {
	if (exporting.value || !state.value.data?.pagination.total) {
		return;
	}

	exporting.value = true;
	exportError.value = '';

	const controller = new AbortController();
	exportController = controller;

	try {
		const base = document.querySelector<HTMLMetaElement>(
			'meta[name="app-base-url"]',
		)?.content;

		if (!base) {
			throw new Error();
		}

		const url = requestUrl(base, filters.value);
		url.pathname += '/export';

		const response = await fetch(url, {
			signal: controller.signal,
			headers: { Accept: 'text/csv' },
		});

		if (!response.ok) {
			throw new Error();
		}

		const objectUrl = URL.createObjectURL(await response.blob());

		if (controller.signal.aborted) {
			URL.revokeObjectURL(objectUrl);
			return;
		}

		const link = document.createElement('a');

		link.href = objectUrl;
		link.download =
			filters.value.mode === 'quarter'
				? 'quarterly-screener.csv'
				: 'financial-screener.csv';

		link.click();

		setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
	} catch {
		if (!controller.signal.aborted) {
			exportError.value =
				'CSV 다운로드에 실패했습니다. 다시 시도해 주세요.';
		}
	} finally {
		if (exportController === controller) {
			exportController = undefined;
			exporting.value = false;
		}
	}
}

const loader = createLoader(value => {
	state.value = value;
});

function request() {
	const base = document.querySelector<HTMLMetaElement>(
		'meta[name="app-base-url"]',
	)?.content;

	if (base) {
		void loader.load(requestUrl(base, filters.value));
	} else {
		state.value = {
			loading: false,
			data: null,
			error: true,
		};
	}
}

function apply(next: ScreenerFilters) {
	cancelExport();

	next = { ...next, year: String(next.year) };
	filters.value = { ...next };
	form.value = { ...next };

	const url = saveFilters(new URL(window.location.href), next);

	if (url.href !== location.href) {
		history.pushState({}, '', url);
	}

	request();
}

function search() {
	apply({ ...form.value, page: '1' });
}

function reset() {
	apply(defaults());
}

function restore() {
	cancelExport();

	filters.value = readFilters(new URL(location.href));
	form.value = { ...filters.value };

	request();
}

onMounted(() => {
	window.addEventListener('popstate', restore);
	request();
});

onBeforeUnmount(() => {
	presetGeneration++;
	window.removeEventListener('popstate', restore);
	loader.cancel();
	cancelExport();
});
</script>

<template>
	<div class="screener-view">
		<div class="page-heading">
			<div>
				<div class="eyebrow">
					<span></span> SCREENER
				</div>

				<h1>재무 스크리너</h1>
				<p>저장된 재무정보로 기업을 찾아보세요.</p>
			</div>
		</div>

		<form class="panel screener-filters" @submit.prevent="search">
			<div class="screener-basic">
				<label>
					기간
					<select v-model="form.mode" @change="changeMode">
						<option value="annual">연간</option>
						<option value="quarter">분기</option>
					</select>
				</label>

				<label v-if="form.mode === 'quarter'">
					분기
					<select v-model="form.quarter">
						<option
							v-for="q in 4"
							:key="q"
							:value="String(q)"
						>
							{{ q }}분기
						</option>
					</select>
				</label>

				<label v-if="form.mode === 'quarter'">
					실적 기준
					<select v-model="form.basis">
						<option value="quarter">개별 분기</option>
						<option value="cumulative">누적</option>
					</select>
				</label>

				<label>
					사업연도
					<input
						v-model="form.year"
						type="number"
						min="2015"
						:max="new Date().getFullYear()"
						required
					>
				</label>

				<label>
					재무제표
					<select v-model="form.scope">
						<option value="CFS">연결</option>
						<option value="OFS">별도</option>
					</select>
				</label>

				<label>
					기업명 또는 종목코드
					<input
						v-model="form.q"
						maxlength="100"
						placeholder="기업 검색"
					>
				</label>

				<label>
					정렬 기준
					<select v-model="form.sort">
						<option value="corp_name">기업명</option>
						<option value="stock_code">종목코드</option>
						<option
							v-for="field in fields"
							:key="field[0]"
							:value="field[0]"
						>
							{{ field[1] }}
						</option>
					</select>
				</label>

				<label>
					정렬 방향
					<select v-model="form.direction">
						<option value="asc">오름차순</option>
						<option value="desc">내림차순</option>
					</select>
				</label>
			</div>

			<details>
				<summary>재무 조건 설정</summary>

				<p>
					<template v-if="form.mode === 'quarter'">
						금액은 원화(KRW) 단위이며 소수도 입력할 수 있습니다.
						개별·누적 기준은 실적과 성장률 및 이익률에 적용됩니다.
						ROE·ROA는 누적 비연율화, 부채·유동비율은 분기 말 기준입니다.
					</template>
					<template v-else>
						금액은 원화(KRW) 원 단위 정수입니다.
					</template>
					금액 조건 또는 금액 정렬 시 원화 기업만 표시합니다.
					비율은 % 기준 소수 둘째 자리까지 입력합니다.
				</p>

				<div class="screener-grid">
					<fieldset
						v-for="field in fields"
						:key="field[0]"
					>
						<legend class="sr-only">
							{{ field[1] }} ({{ field[2] }})
						</legend>

						<div
							class="screener-group-title"
							aria-hidden="true"
						>
							{{ field[1] }} ({{ field[2] }})
						</div>

						<label>
							최소
							<input
								v-if="form.mode === 'quarter'"
								v-model="form[`${field[0]}_min`]"
								type="text"
								inputmode="decimal"
							>
							<input
								v-else
								:value="form[`${field[0]}_min`]"
								@input="form[`${field[0]}_min`] = ($event.target as HTMLInputElement).value"
								type="number"
								:step="field[2] === '%' ? '0.01' : '1'"
							>
						</label>

						<label>
							최대
							<input
								v-if="form.mode === 'quarter'"
								v-model="form[`${field[0]}_max`]"
								type="text"
								inputmode="decimal"
							>
							<input
								v-else
								:value="form[`${field[0]}_max`]"
								@input="form[`${field[0]}_max`] = ($event.target as HTMLInputElement).value"
								type="number"
								:step="field[2] === '%' ? '0.01' : '1'"
							>
						</label>
					</fieldset>
				</div>
			</details>

			<div class="screener-actions">
				<button
					type="button"
					class="compare-button secondary"
					@click="reset"
				>
					초기화
				</button>

				<button class="compare-button" type="submit">
					조회
				</button>
			</div>

			<section v-if="!authChecking" class="preset-panel" aria-label="저장 조건">
				<template v-if="authenticated">
					<div class="preset-toolbar">
						<template v-if="presets.length">
							<select v-model="presetId" aria-label="저장된 조건"
								:disabled="presetBusy || presetLoading || presetStale"
								@change="presetError = ''; presetNotice = ''">
								<option value="">저장 조건 선택</option>
								<option v-for="preset in presets" :key="preset.id" :value="String(preset.id)">{{ preset.name }}</option>
							</select>
							<button type="button" class="compare-button secondary"
								:disabled="presetBusy || presetLoading || presetStale || !presetId"
								@click="loadPreset">불러오기</button>
						</template>
						<button type="button" class="compare-button secondary"
							:disabled="presetBusy || presetLoading || presetStale || !state.data || state.loading || state.error"
							:aria-expanded="savePresetOpen"
							@click="savePresetOpen = !savePresetOpen; managePresetOpen = false; presetError = ''; presetNotice = ''; presetName = ''">조건 저장</button>
						<button v-if="presetId" type="button" class="compare-button secondary"
							:disabled="presetBusy || presetLoading || presetStale"
							:aria-expanded="managePresetOpen"
							@click="managePresetOpen = !managePresetOpen; savePresetOpen = false; presetError = ''; presetNotice = ''">조건 관리</button>
					</div>
					<div v-if="savePresetOpen" class="preset-editor">
						<input v-model="presetName" maxlength="60" aria-label="조건 이름"
							placeholder="저장할 조건 이름" :disabled="presetBusy"
							@keydown.enter.prevent="presetName.trim() && mutatePreset('create')">
						<button type="button" class="compare-button"
							:disabled="presetBusy || presetLoading || presetStale || !presetName.trim() || !state.data || state.loading || state.error"
							@click="mutatePreset('create')">저장</button>
						<button type="button" class="compare-button secondary" :disabled="presetBusy"
							@click="savePresetOpen = false; presetName = ''">취소</button>
						<p class="preset-hint">마지막으로 조회한 검색 조건을 저장합니다.</p>
					</div>
					<div v-if="managePresetOpen && presetId" class="preset-management">
						<button type="button" class="compare-button secondary"
							:disabled="presetBusy || presetLoading || presetStale" @click="mutatePreset('rename')">이름 변경</button>
						<button type="button" class="compare-button secondary"
							:disabled="presetBusy || presetLoading || presetStale || !state.data || state.loading || state.error"
							@click="mutatePreset('overwrite')">덮어쓰기</button>
						<button type="button" class="compare-button secondary preset-delete"
							:disabled="presetBusy || presetLoading || presetStale" @click="mutatePreset('delete')">삭제</button>
					</div>
					<p v-if="presetLoading" class="preset-hint" role="status">저장 조건을 불러오는 중입니다.</p>
					<p v-if="presetError" class="preset-error" role="alert">{{ presetError }}</p>
					<button v-if="presetStale && !presetLoading" type="button" class="retry-button"
						@click="presetError = ''; reloadPresets()">다시 불러오기</button>
					<p v-if="presetNotice" class="preset-notice" role="status">{{ presetNotice }}</p>
				</template>
				<p v-else class="preset-hint">검색 조건을 저장하려면 <button type="button" class="account-link" @click="emit('login')">로그인</button>하세요.</p>
			</section>
		</form>

		<section
			class="panel screener-results"
			aria-labelledby="screener-title"
			:aria-busy="state.loading"
		>
			<div class="panel-heading">
				<div>
					<h2 id="screener-title">
						검색 결과
						<span
							v-if="state.data"
							class="screener-count"
						>
							{{ state.data.pagination.total.toLocaleString() }}개 기업
						</span>
					</h2>

					<details
						v-if="state.data && filters.mode !== 'quarter'"
						class="screener-coverage"
					>
						<summary>수집 현황 자세히 보기</summary>

						<p>
							{{ state.data.pagination.total.toLocaleString() }}개 기업
							· 수집 {{ state.data.coverage.count.toLocaleString() }}
							/ 활성 {{ state.data.coverage.active_companies.toLocaleString() }}개
							· 불완전 {{ state.data.coverage.incomplete.toLocaleString() }}개
							· 기준 {{ state.data.coverage.oldest || '—' }}
							~ {{ state.data.coverage.newest || '—' }}
						</p>

						<p v-if="state.data.coverage.latest_run">
							최근 수집
							{{
								state.data.coverage.latest_run.status === 'completed'
									? '완료'
									: state.data.coverage.latest_run.status === 'running'
										? '진행 중'
										: '중단'
							}}
							· 연결·별도 합계 성공 {{ state.data.coverage.latest_run.success }},
							누락 {{ state.data.coverage.latest_run.missing }},
							실패 {{ state.data.coverage.latest_run.failed }}
						</p>
					</details>

					<p v-if="state.data && filters.mode === 'quarter'">
						{{ state.data.pagination.total.toLocaleString() }}개 기업
						· 수집 {{ state.data.coverage.count.toLocaleString() }}개
					</p>

					<p
						v-if="state.data?.coverage.latest_run && filters.mode === 'quarter'"
					>
						최근 수집
						{{
							state.data.coverage.latest_run.status === 'completed'
								? '완료'
								: state.data.coverage.latest_run.status === 'running'
									? '진행 중'
									: '중단'
						}}
						· 연결·별도 합계 성공 {{ state.data.coverage.latest_run.success }},
						누락 {{ state.data.coverage.latest_run.missing }},
						실패 {{ state.data.coverage.latest_run.failed }}
					</p>
				</div>

				<button
					type="button"
					class="compare-button secondary screener-export"
					:disabled="state.loading || exporting || !state.data?.pagination.total"
					@click="exportResults"
				>
					{{ exporting ? '다운로드 준비 중…' : '전체 결과 CSV 다운로드' }}
				</button>
			</div>

			<p
				v-if="watchError && authenticated"
				class="directory-error"
				role="alert"
			>
				{{ watchError }}

				<button
					type="button"
					class="retry-button"
					@click="$emit('watchRetry')"
				>
					다시 불러오기
				</button>
			</p>

			<p v-if="exportError" role="alert">
				{{ exportError }}
			</p>

			<p
				v-if="state.loading"
				class="directory-message"
				role="status"
			>
				기업을 불러오는 중입니다.
			</p>

			<p
				v-else-if="state.error"
				class="directory-message"
				role="alert"
			>
				조회할 수 없습니다. 입력 조건을 확인해 주세요.

				<button
					type="button"
					class="retry-button"
					@click="request"
				>
					다시 시도
				</button>
			</p>

			<template v-else-if="state.data">
				<p
					v-if="!state.data.coverage.count"
					class="directory-message"
					role="status"
				>
					선택한 연도와 재무제표의 수집 자료가 없습니다.
				</p>

				<p
					v-else-if="!state.data.data.length"
					class="directory-message"
					role="status"
				>
					조건에 맞는 기업이 없습니다.
				</p>

				<template v-else>
					<p
						id="screener-table-description"
						class="table-description"
					>
						{{
							filters.mode === 'quarter'
								? filters.quarter + '분기 · ' + (filters.basis === 'quarter' ? '개별' : '누적')
								: '연간 사업보고서 기준'
						}}
						· 금액은 표시된 통화 단위 · —는 계산 불가
					</p>

					<p class="table-scroll-hint">
						표를 좌우로 스크롤해 더 많은 항목을 확인하세요.
					</p>

					<div
						class="statement-scroll screener-table"
						tabindex="0"
						aria-label="스크리너 결과 가로 스크롤"
					>
						<table aria-describedby="screener-table-description">
							<caption class="sr-only">
								재무 스크리너 결과
							</caption>

							<thead>
								<tr>
									<th scope="col">기업</th>

									<th
										scope="col"
										class="screener-watch-cell"
									>
										관심
									</th>

									<th scope="col">통화</th>

									<th
										v-if="filters.mode === 'quarter'"
										scope="col"
									>
										수집 상태
									</th>

									<th
										v-for="field in resultFields"
										:key="field[0]"
										scope="col"
									>
										{{ field[1] }}
									</th>
								</tr>
							</thead>

							<tbody>
								<tr
									v-for="company in state.data.data"
									:key="company.corp_code"
								>
									<th scope="row">
										<button
											type="button"
											class="retry-button"
											@click="$emit('select', company)"
										>
											<span class="screener-company-name">
												{{ company.corp_name }}
											</span>

											<span class="screener-company-code">
												{{ company.stock_code }}
											</span>
										</button>
									</th>

									<td class="screener-watch-cell">
										<button
											v-if="!authenticated && !authChecking"
											type="button"
											class="screener-watch"
											:aria-label="`${company.corp_name} 관심기업 등록 로그인`"
											@click="$emit('login')"
										>
											<span aria-hidden="true">☆</span>
										</button>

										<button
											v-else
											type="button"
											class="screener-watch"
											:disabled="authChecking || !watchLoaded || watchLoading || watchPending.includes(company.corp_code)"
											:aria-pressed="watchedCompanies.some(c => c.corp_code === company.corp_code)"
											:aria-label="`${company.corp_name} 관심기업 변경`"
											@click="$emit('toggle', company, watchedCompanies.some(c => c.corp_code === company.corp_code))"
										>
											{{
												watchedCompanies.some(c => c.corp_code === company.corp_code)
													? '★'
													: '☆'
											}}
										</button>
									</td>

									<td>
										{{ company.currency || '—' }}
									</td>

									<td v-if="filters.mode === 'quarter'">
										{{ statusLabels[String(company.status)] || '확인 불가' }}
									</td>

									<td
										v-for="field in resultFields"
										:key="field[0]"
									>
										{{
											displayScaled(
												company[field[0]] as string | null,
												field[2] === '%'
											)
										}}
									</td>
								</tr>
							</tbody>
						</table>
					</div>
				</template>

				<nav
					v-if="state.data.coverage.count"
					class="disclosure-pagination"
					aria-label="스크리너 페이지"
				>
					<button
						type="button"
						:disabled="Number(filters.page) <= 1"
						@click="apply({ ...filters, page: String(Number(filters.page) - 1) })"
					>
						이전
					</button>

					<span>
						{{ state.data.pagination.page }}
						/ {{ state.data.pagination.last_page }}
					</span>

					<button
						type="button"
						:disabled="Number(filters.page) >= state.data.pagination.last_page"
						@click="apply({ ...filters, page: String(Number(filters.page) + 1) })"
					>
						다음
					</button>
				</nav>
			</template>
		</section>
	</div>
</template>

<style scoped>
.preset-panel { margin-top: 20px; padding-top: 16px; border-top: 1px solid #e7ecf2; font-size: 12px; }
.preset-toolbar, .preset-editor, .preset-management { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.preset-toolbar select { flex: 0 1 260px; min-width: 0; }
.preset-panel .compare-button { min-height: 40px; padding: 0 14px; }
.preset-editor, .preset-management { margin-top: 12px; padding: 12px; border: 1px solid #e7ecf2; border-radius: 6px; background: #f8fafc; }
.preset-editor input { flex: 1 1 180px; max-width: 320px; }
.preset-hint { margin: 0; color: #5f7185; line-height: 1.6; }
.preset-editor .preset-hint { flex-basis: 100%; }
.preset-notice, .preset-error { margin: 10px 0 0; line-height: 1.6; overflow-wrap: anywhere; }
.preset-notice { color: #246c4d; }
.preset-error { color: #a34343; }
.preset-management .preset-delete { border-color: #d8a3a3; color: #a34343; }
@media (max-width: 767px) {
	.preset-toolbar select, .preset-editor input { flex: 1 1 100%; max-width: none; }
	.preset-toolbar .compare-button, .preset-editor .compare-button, .preset-management .compare-button { flex: 1 1 auto; }
}
@media (min-width: 768px) and (max-width: 900px) {
	:global(.app-shell:has(.screener-view) .breadcrumb) { display: none; }
}
</style>
