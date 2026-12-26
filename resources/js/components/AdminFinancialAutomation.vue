<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { adminRequest } from '../admin';
import { AuthError } from '../auth';

const props = defineProps<{ base: string; token: string }>();
const emit = defineEmits<{ 'refresh-auth': [] }>();
const result = ref<any>(null), detail = ref<any>(null);
const year = ref(''), report = ref(''), status = ref(''), page = ref(1), selected = ref<number | null>(null);
const newYear = ref(String(new Date().getFullYear())), newReport = ref('11013'), listed = ref(true);
const loading = ref(false), detailLoading = ref(false), saving = ref(false), error = ref(''), success = ref('');
const receipt = ref(''), eventResult = ref<any>(null), eventError = ref(''), eventLoading = ref(false);
let generation = 0, detailGeneration = 0;

const reports: Record<string, string> = {
    '11013': '1분기',
    '11012': '반기',
    '11014': '3분기',
    '11011': '사업보고서',
};

const states: Record<string, string> = {
    ready: '대기',
    running: '실행 중 또는 복구 대기',
    waiting: '재시도 대기',
    paused: '일시정지',
    held: '보류',
    missing: '누락',
    completed: '완료',
    failed: '실패',
};

const resourceNames: Record<string, string> = {
    filesystem_free_bytes: '서버 파일시스템 여유',
    database_bytes: 'DB 사용량',
    memory_bytes: 'PHP 프로세스 메모리',
    quota_free_bytes: '계정 추정 여유 공간',
};

const errors: Record<string, string> = {
    configuration: '보호 기준 설정 확인 필요',
    filesystem_unknown: '파일시스템 측정 불가',
    filesystem_full: '파일시스템 여유 부족',
    database_unknown: 'DB 용량 측정 불가',
    database_full: 'DB 용량 기준 초과',
    memory_limit: 'PHP 메모리 기준 초과',
    quota_full: '계정 추정 여유 공간 부족',
    quota_unknown: '계정 사용량 보고서 확인 필요',
    data_error: '수집 데이터 오류',
    unavailable: 'DART 일시 장애',
    limit: 'DART 호출 한도',
    unexpected: '예상하지 못한 오류',
    recovery_exhausted: '복구 시도 횟수 초과',
    invalid_response: '응답 형식 오류',
    run_missing: '연결된 수집 이력 없음',
    lock_busy: '수집기 사용 중',
    receipt_conflict: '접수번호 정보 충돌 확인 필요',
};

const reportStates: Record<string, string> = {
    valid: '유효', missing: '없음', expired: '만료', invalid: '손상 또는 형식 불일치',
    future: '측정 시각 오류', failed: '측정 실패 또는 진행 중', configuration: '설정 확인 필요',
};
const reportErrors: Record<string, string> = {
    home_measurement: 'HOME 측정 실패', database_measurement: 'MariaDB 측정 실패',
    measurement_timeout: '측정 시간 초과', measurement_failed: '측정 실패', measurement_invalid: '측정값 오류',
};

function bytes(value: unknown) {
    const n = Number(value);

    if (value == null || !Number.isFinite(n)) {
        return '측정 불가';
    }

    const isGiB = n >= 1073741824;
    const size = n / (isGiB ? 1073741824 : 1048576);

    return `${size.toLocaleString('ko-KR', {
        maximumFractionDigits: 1,
    })} ${isGiB ? 'GiB' : 'MiB'}`;
}

function reportError(e: unknown) {
    error.value = e instanceof AuthError ? e.message : '요청을 처리하지 못했습니다.';
    if (e instanceof AuthError && [401, 403].includes(e.status)) emit('refresh-auth');
}

async function findEvent() {
    eventResult.value = null;
    eventError.value = '';
    if (!/^[0-9]{14}$/.test(receipt.value)) { eventError.value = '접수번호 14자리를 입력해 주세요.'; return; }
    eventLoading.value = true;
    try {
        eventResult.value = await adminRequest(props.base, 'financial-automation/event', props.token, { receipt: receipt.value });
    } catch (e) {
        eventError.value = e instanceof AuthError && e.status === 404 ? '해당 접수번호의 공시가 없습니다.' : '공시 조회에 실패했습니다.';
        if (e instanceof AuthError && [401, 403].includes(e.status)) emit('refresh-auth');
    } finally { eventLoading.value = false; }
}

function save() {
    const url = new URL(location.href);
    for (const [key, value] of Object.entries({
        financial_year: year.value,
        financial_report: report.value,
        financial_status: status.value,
        financial_page: page.value > 1 ? String(page.value) : '',
        financial_detail: selected.value ? String(selected.value) : '',
    })) {
        if (value) url.searchParams.set(key, value);
        else url.searchParams.delete(key);
    }
    history.pushState(history.state, '', url);
}

function restore() {
    const params = new URL(location.href).searchParams;
    year.value = /^\d{4}$/.test(params.get('financial_year') ?? '') ? params.get('financial_year')! : '';
    report.value = reports[params.get('financial_report') ?? ''] ? params.get('financial_report')! : '';
    status.value = states[params.get('financial_status') ?? ''] ? params.get('financial_status')! : '';
    const p = params.get('financial_page') ?? '1';
    page.value = /^[1-9]\d{0,5}$/.test(p) ? Number(p) : 1;
    const id = params.get('financial_detail') ?? '';
    selected.value = /^[1-9]\d{0,9}$/.test(id) ? Number(id) : null;
    void load();
}

async function load() {
    const current = ++generation;
    ++detailGeneration;
    detail.value = null;
    detailLoading.value = false;
    loading.value = true;
    error.value = '';

    try {
        const response = await adminRequest(props.base, 'financial-automation', props.token, {
            year: year.value,
            report: report.value,
            status: status.value,
            page: String(page.value),
        });

        if (current !== generation) return;
        result.value = response;

        if (selected.value && response.jobs.data.some((job: any) => job.id === selected.value)) {
            void loadDetail();
        } else {
            selected.value = null;
        }
    } catch (e) {
        if (current === generation) reportError(e);
    } finally {
        if (current === generation) loading.value = false;
    }
}

async function loadDetail(failurePage = 1) {
    if (!selected.value) return;
    const current = ++detailGeneration;
    detailLoading.value = true;

    try {
        const response = await adminRequest(
            props.base,
            `financial-automation/${selected.value}`,
            props.token,
            { page: String(failurePage) },
        );

        if (current === detailGeneration) detail.value = response;
    } catch (e) {
        if (current === detailGeneration) reportError(e);
    } finally {
        if (current === detailGeneration) detailLoading.value = false;
    }
}

function filter() {
    page.value = 1;
    selected.value = null;
    success.value = '';
    save();
    void load();
}

function turn(next: number) {
    page.value = next;
    selected.value = null;
    save();
    void load();
}

function toggle(id: number) {
    selected.value = selected.value === id ? null : id;
    detail.value = null;
    ++detailGeneration;
    save();
    if (selected.value) void loadDetail();
}

async function register() {
    if (saving.value) return;
    saving.value = true;
    error.value = '';
    success.value = '';

    try {
        const r = await adminRequest(
            props.base,
            'financial-automation',
            props.token,
            {},
            {
                year: Number(newYear.value),
                report: newReport.value,
                krx_listed_only: listed.value,
            },
            fetch,
            'POST',
        );

        success.value = r.message;
        await load();
    } catch (e) {
        reportError(e);
    } finally {
        saving.value = false;
    }
}

async function control(id: number, action: 'pause' | 'resume') {
    if (saving.value) return;
    saving.value = true;
    error.value = '';
    success.value = '';

    try {
        const r = await adminRequest(
            props.base,
            `financial-automation/${id}`,
            props.token,
            {},
            { action },
        );

        success.value = r.message;
        await load();
    } catch (e) {
        reportError(e);
    } finally {
        saving.value = false;
    }
}

async function resumeDiscovery(id: number) {
    if (saving.value) return;
    saving.value = true; error.value = ''; success.value = '';
    try {
        const response = await adminRequest(props.base, `financial-automation/discovery/${id}/resume`, props.token, {}, { action: 'resume' });
        success.value = response.message;
        await load();
    } catch (e) { reportError(e); } finally { saving.value = false; }
}

onMounted(() => {
    window.addEventListener('popstate', restore);
    restore();
});

onBeforeUnmount(() => {
    generation++;
    detailGeneration++;
    window.removeEventListener('popstate', restore);
});
</script>

<template>
    <div v-if="error" class="auth-error admin-message" role="alert">
        {{ error }}
        <button class="admin-button" @click="load">다시 시도</button>
    </div>

    <div v-if="success" class="account-success admin-message" role="status">
        {{ success }}
    </div>

    <div v-if="loading && !result" class="panel admin-panel" role="status">
        수집 현황을 불러오는 중입니다…
    </div>

    <template v-if="result">
        <section class="panel admin-panel financial-panel">
            <h2 class="financial-section-title">자동 발견 및 기업별 수집</h2>
            <p v-if="!result.discovery">자동 발견 데이터 구조가 준비되지 않았습니다.</p>
            <template v-else>
                <h3>최근 발견 실행</h3>
                <p v-if="!result.discovery.runs.length" class="admin-empty">발견 실행이 없습니다.</p>
                <ul v-else><li v-for="run in result.discovery.runs" :key="run.id">{{ run.window_start }} ~ {{ run.window_end }} · {{ run.detail_type }} · {{ run.status }}<template v-if="run.response_count != null"> · 응답 {{ run.response_count }} · 중복 {{ run.duplicate_count }} · 유형 불일치 {{ run.mismatch_count }} · 후보 {{ run.candidate_count }} · 보류 {{ run.held_count }}</template><template v-if="run.error_code"> · {{ errors[run.error_code] ?? run.error_code }}</template></li></ul>
                <h3>최근 공시</h3>
                <p v-if="!result.discovery.events.length" class="admin-empty">발견된 공시가 없습니다.</p>
                <ul v-else><li v-for="event in result.discovery.events" :key="event.id">{{ event.corp_name ?? '기업 미확인' }} · {{ event.report_name }} · {{ event.receipt }} · {{ event.status }}<template v-if="event.reason"> · {{ errors[event.reason] ?? event.reason }}</template></li></ul>
                <form class="admin-filters" @submit.prevent="findEvent">
                    <label>접수번호로 공시 조회<input v-model.trim="receipt" inputmode="numeric" maxlength="14" autocomplete="off" /></label>
                    <button class="admin-button" type="submit" :disabled="eventLoading">조회</button>
                </form>
                <p v-if="eventError" role="alert">{{ eventError }}</p>
                <div v-if="eventResult" class="admin-detail" aria-live="polite">
                    <p>{{ eventResult.event.corp_name ?? '기업 미확인' }} · {{ eventResult.event.report_name }} · {{ eventResult.event.receipt }} · {{ eventResult.event.status }}<template v-if="eventResult.event.reason"> · {{ errors[eventResult.event.reason] ?? eventResult.event.reason }}</template></p>
                    <p v-if="eventResult.target">수집 대상 · {{ states[eventResult.target.status] ?? eventResult.target.status }}<template v-if="eventResult.target.reason"> · {{ errors[eventResult.target.reason] ?? eventResult.target.reason }}</template><template v-if="eventResult.target.run_id"> · 실행 #{{ eventResult.target.run_id }} · {{ states[eventResult.target.run_status] ?? eventResult.target.run_status }} · {{ eventResult.target.processed }} / {{ eventResult.target.target_limit }}</template></p>
                    <p v-else>연결된 수집 대상이 없습니다.</p>
                </div>
                <h3>최근 기업별 대상</h3>
                <p v-if="!result.discovery.targets.length" class="admin-empty">기업별 대상이 없습니다.</p>
                <ul v-else><li v-for="target in result.discovery.targets" :key="target.id">{{ target.corp_name }} · {{ target.year }} {{ reports[target.report] ?? target.report }} · {{ states[target.status] ?? target.status }}<template v-if="target.reason"> · {{ errors[target.reason] ?? target.reason }}</template><template v-if="target.run_id && target.target_limit"> · 실행 #{{ target.run_id }} {{ target.processed }} / {{ target.target_limit }}</template> <button v-if="result.enabled && target.status === 'held' && target.run_id && target.run_status === 'interrupted'" class="admin-button" :disabled="saving" @click="resumeDiscovery(target.run_id)">실행 재개</button></li></ul>
            </template>
        </section>
        <section class="panel admin-panel financial-panel">
            <div class="admin-title">
                <h2 class="financial-section-title">수집 및 자원 현황</h2>
                <button class="admin-button" :disabled="loading" @click="load">
                    새로고침
                </button>
            </div>

            <div class="financial-summary">
                <span>
                    자동 수집:
                    <strong>{{ result.enabled ? '활성화' : '비활성화' }}</strong>
                </span>
                <span>예약 상태: 확인 불가</span>
            </div>

            <p v-if="result.resource_error" class="auth-error financial-warning" role="status">
                보호 경고: {{ errors[result.resource_error] ?? result.resource_error }}
            </p>

            <div class="financial-resources">
                <div v-for="(name, key) in resourceNames" :key="key">
                    <strong>{{ name }}</strong>
                    <span>{{ bytes(result.resources[key]) }}</span>
                    <small>
                        기준: {{ result.thresholds[key] == null
                            ? '설정 안 됨'
                            : (key === 'filesystem_free_bytes' || key === 'quota_free_bytes'
                                ? '최소 '
                                : '최대 ') + bytes(result.thresholds[key]) }}
                    </small>
                </div>
            </div>

            <p v-if="result.resources.quota_report" class="financial-resource-note">
                계정 사용량 추정: {{ bytes(result.resources.quota_report.used_bytes) }} ·
                보정: {{ bytes(result.resources.quota_report.correction_bytes) }} ·
                측정 시각: {{ result.resources.quota_report.measured_at ? new Date(result.resources.quota_report.measured_at * 1000).toLocaleString('ko-KR') : '확인 불가' }} ·
                보고서: {{ reportStates[result.resources.quota_report.status] ?? '확인 불가' }}
                <template v-if="result.resources.quota_report.error"> · {{ reportErrors[result.resources.quota_report.error] ?? '측정 오류' }}</template>
            </p>

            <p class="financial-resource-note">
                계정 사용량은 HOME과 외부 MariaDB 사용량 및 보정값을 합한 추정치입니다. 실제 할당량과 다를 수 있습니다.
            </p>
        </section>

        <section class="panel admin-panel financial-panel">
            <h2 class="financial-section-title">작업 등록</h2>

            <form class="admin-filters financial-register-form" @submit.prevent="register">
                <label>
                    사업연도
                    <input v-model="newYear" type="number" min="2015" :max="new Date().getFullYear()" required>
                </label>

                <label>
                    보고서
                    <select v-model="newReport">
                        <option v-for="(name, code) in reports" :key="code" :value="code">
                            {{ name }}
                        </option>
                    </select>
                </label>

                <label class="financial-checkbox">
                    <input v-model="listed" type="checkbox">
                    KRX 상장기업만
                </label>

                <button class="admin-button admin-button-primary" :disabled="saving">
                    등록
                </button>
            </form>
        </section>

        <section class="panel admin-panel financial-panel">
            <div class="admin-title">
                <h2 class="financial-section-title">작업 목록</h2>
                <span>총 {{ result.jobs.total }}건</span>
            </div>

            <form class="admin-filters financial-search-form" @submit.prevent="filter">
                <label>
                    사업연도
                    <input v-model="year" type="number" min="2015" :max="new Date().getFullYear()" placeholder="전체">
                </label>

                <label>
                    보고서
                    <select v-model="report">
                        <option value="">전체</option>
                        <option v-for="(name, code) in reports" :key="code" :value="code">
                            {{ name }}
                        </option>
                    </select>
                </label>

                <label>
                    상태
                    <select v-model="status">
                        <option value="">전체</option>
                        <option v-for="(name, code) in states" :key="code" :value="code">
                            {{ name }}
                        </option>
                    </select>
                </label>

                <button class="admin-button admin-button-primary">검색</button>
            </form>

            <p v-if="loading" role="status">불러오는 중입니다…</p>

            <p v-else-if="!result.jobs.data.length" class="admin-empty">
                등록된 작업이 없습니다.
            </p>

            <div v-else class="financial-job-list">
                <article v-for="job in result.jobs.data" :key="job.id" class="financial-job">
                    <div class="financial-job-heading">
                        <strong>{{ job.year }}년 {{ reports[job.report] ?? job.report }}</strong>
                        <span>{{ states[job.status] ?? job.status }}</span>
                        <button class="admin-button" :aria-expanded="selected === job.id" @click="toggle(job.id)">
                            {{ selected === job.id ? '상세 접기' : '상세' }}
                        </button>
                    </div>

                    <p>
                        처리 {{ job.processed ?? '—' }}개 기업 ·
                        성공 {{ job.success ?? '—' }} ·
                        누락 {{ job.missing ?? '—' }} ·
                        실패 {{ job.failed ?? '—' }}
                    </p>

                    <p>
                        최근 실행 {{ job.last_run_at ?? '없음' }}
                        <template v-if="job.error_code">
                            · 원인: {{ errors[job.error_code] ?? job.error_code }}
                        </template>
                    </p>

                    <div v-if="selected === job.id" class="admin-detail">
                        <p v-if="detailLoading" role="status">상세를 불러오는 중입니다…</p>

                        <template v-else-if="detail">
                            <p>
                                작업 #{{ job.id }} ·
                                수집 이력 {{ job.run_id ?? '없음' }} ·
                                대상 {{ job.krx_listed_only ? 'KRX 상장기업' : '전체 기업' }} ·
                                재시도 {{ job.attempts }}회
                            </p>

                            <p>
                                다음 시도 {{ job.available_at ?? '없음' }} ·
                                전체 대상 수가 고정되어 있지 않아 진행률은 확인할 수 없습니다.
                            </p>

                            <ul v-if="detail.failures?.data.length">
                                <li v-for="failure in detail.failures.data" :key="failure.id">
                                    기업 #{{ failure.company_id }} ·
                                    {{ failure.scope }} ·
                                    {{ errors[failure.reason] ?? failure.reason }}
                                </li>
                            </ul>

                            <div v-if="detail.failures?.last_page > 1" class="admin-pagination">
                                <button class="admin-button" :disabled="detail.failures.current_page <= 1" @click="loadDetail(detail.failures.current_page - 1)">
                                    이전
                                </button>
                                <span>{{ detail.failures.current_page }} / {{ detail.failures.last_page }}</span>
                                <button class="admin-button" :disabled="detail.failures.current_page >= detail.failures.last_page" @click="loadDetail(detail.failures.current_page + 1)">
                                    다음
                                </button>
                            </div>

                            <button v-if="['ready', 'waiting', 'running'].includes(job.status)" class="admin-button" :disabled="saving" @click="control(job.id, 'pause')">
                                일시정지
                            </button>

                            <button v-if="['paused', 'failed'].includes(job.status) && detail.run?.status !== 'completed'" class="admin-button" :disabled="saving" @click="control(job.id, 'resume')">
                                재개
                            </button>
                        </template>
                    </div>
                </article>
            </div>

            <div v-if="result.jobs.last_page > 1" class="admin-pagination">
                <button class="admin-button" :disabled="page <= 1" @click="turn(page - 1)">이전</button>
                <span>{{ result.jobs.current_page }} / {{ result.jobs.last_page }}</span>
                <button class="admin-button" :disabled="page >= result.jobs.last_page" @click="turn(page + 1)">다음</button>
            </div>
        </section>
    </template>
</template>

<style scoped>
.financial-panel .financial-section-title {
    font-size: 1.125rem;
    font-weight: 700;
    line-height: 1.5;
}

.financial-panel > .financial-section-title {
    margin-bottom: 16px;
}

.financial-summary {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 24px;
    margin: 16px 0;
    font-size: 0.875rem;
}

.financial-warning {
    margin-bottom: 20px;
}

.financial-resources {
    gap: 16px;
}

.financial-resources > div {
    min-width: 0;
    padding: 16px;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
}

.financial-resources > div > span {
    font-size: 1.125rem;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    overflow-wrap: anywhere;
}

.financial-resource-note {
    margin-top: 16px;
    color: #64748b;
    font-size: 0.8125rem;
    line-height: 1.6;
}

.financial-panel .financial-register-form {
    grid-template-columns: minmax(0, 160px) minmax(0, 240px) minmax(0, 1fr) auto;
    align-items: end;
    gap: 12px;
}

.financial-panel .financial-search-form {
    grid-template-columns: minmax(0, 160px) minmax(0, 240px) minmax(0, 240px) auto;
    align-items: end;
    gap: 12px;
    margin-top: 16px;
    margin-bottom: 24px;
}

.financial-panel .financial-checkbox {
    min-height: 42px;
    align-items: center;
}

.financial-job p {
    margin-top: 8px;
    overflow-wrap: anywhere;
    line-height: 1.6;
}

@media (max-width: 900px) {
    .financial-panel .financial-register-form,
    .financial-panel .financial-search-form {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 560px) {
    .financial-panel .financial-register-form,
    .financial-panel .financial-search-form {
        grid-template-columns: minmax(0, 1fr);
    }

    .financial-panel .financial-register-form > button,
    .financial-panel .financial-search-form > button {
        width: 100%;
    }

    .financial-resources > div {
        padding: 12px;
    }
}
@media (min-width: 901px) {
    .financial-panel .financial-register-form {
        grid-template-columns: 160px 240px max-content 80px;
    }

    .financial-panel .financial-search-form {
        grid-template-columns: 160px 240px 240px 80px;
    }
}
</style>
