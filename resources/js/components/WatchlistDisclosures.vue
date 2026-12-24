<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import type { Company } from '../company';
import type { WatchlistCompany } from '../useWatchlist';
import { disclosureUrl, displayDate, marketName } from '../disclosures';
import { createWatchDisclosureLoader, markDisclosureRead, watchDisclosureUrl, type WatchDisclosure, type WatchDisclosureState } from '../watchlistDisclosures';

const props = defineProps<{ userId: number | null; companies: WatchlistCompany[]; ready: boolean; group: string }>();
defineEmits<{ select: [company: Company] }>();
const company = ref(''), type = ref(''), page = ref(1);
const state = ref<WatchDisclosureState>({ loading: false, result: null, error: '' });
const pending = ref<string[]>([]), readError = ref('');
let session = 0;
const loader = createWatchDisclosureLoader(value => { state.value = value; });
function base(): string { const value = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content; if (!value) throw new Error('앱 주소를 확인할 수 없습니다.'); return value; }
function load() {
    if (!props.userId || !props.ready || !props.companies.length) { loader.cancel(); state.value = { loading: false, result: null, error: '' }; return; }
    try { void loader.load(watchDisclosureUrl(base(), { corpCode: company.value, type: type.value, page: page.value, group: props.group })); }
    catch { state.value = { loading: false, result: null, error: '관심기업 공시를 불러오지 못했습니다.' }; }
}
watch(() => props.userId, () => { session++; company.value = ''; type.value = ''; page.value = 1; pending.value = []; readError.value = ''; loader.cancel(); state.value = { loading: false, result: null, error: '' }; }, { flush: 'sync' });
watch(() => props.group, () => { company.value = ''; page.value = 1; }, { flush: 'sync' });
watch([() => props.userId, () => props.ready, () => props.group, () => props.companies.map(c => c.corp_code).join(','), company, type, page], () => {
    if (company.value && !props.companies.some(c => c.corp_code === company.value)) { company.value = ''; page.value = 1; return; }
    load();
}, { immediate: true });
function changeFilter() { page.value = 1; }
async function mark(item: WatchDisclosure) {
    if (item.is_read || pending.value.includes(item.rcept_no) || !props.userId) return;
    const current = session; const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    if (!token) { readError.value = '보안 세션을 확인할 수 없습니다. 새로고침해 주세요.'; return; }
    pending.value = [...pending.value, item.rcept_no]; readError.value = '';
    try {
        await markDisclosureRead(base(), token, item.corp_code, item.rcept_no, item.read_token);
        if (current === session) {
            item.is_read = true; item.is_new = false;
            const visible = state.value.result?.data.find(row => row.corp_code === item.corp_code && row.rcept_no === item.rcept_no);
            if (visible) { visible.is_read = true; visible.is_new = false; }
            if (state.value.loading) load();
        }
    } catch (error) { if (current === session) readError.value = error instanceof Error ? error.message : '읽음 상태를 저장하지 못했습니다.'; }
    finally { if (current === session) pending.value = pending.value.filter(id => id !== item.rcept_no); }
}
onBeforeUnmount(() => { session++; loader.cancel(); });
</script>

<template>
    <section class="panel watch-disclosures" aria-labelledby="watch-disclosure-title">
        <div class="panel-heading"><div><h2 id="watch-disclosure-title">관심기업 최근 공시</h2><p>한국 시간 기준 최근 30일 · 최근 7일 이내 미열람 공시는 새 공시로 표시합니다.</p></div></div>
        <div class="watch-disclosure-filters"><label>기업<select v-model="company" @change="changeFilter"><option value="">전체 관심기업</option><option v-for="item in companies" :key="item.corp_code" :value="item.corp_code">{{ item.corp_name }}</option></select></label><label>공시 유형<select v-model="type" @change="changeFilter"><option value="">전체 유형</option><option value="A">정기공시</option><option value="B">주요사항보고</option><option value="C">발행공시</option><option value="D">지분공시</option><option value="E">기타공시</option><option value="F">외부감사관련</option><option value="G">펀드공시</option><option value="H">자산유동화</option><option value="I">거래소공시</option><option value="J">공정위공시</option></select></label></div>
        <p v-if="state.loading" class="financial-message" role="status">관심기업 공시를 불러오는 중입니다.</p>
        <p v-else-if="state.error" class="financial-message" role="alert">{{ state.error }} <button type="button" class="retry-button" @click="load">다시 시도</button></p>
        <template v-else-if="state.result">
            <p v-if="state.result.meta.partial || state.result.meta.truncated || state.result.meta.stale" class="watch-disclosure-notice" role="status"><span v-if="state.result.meta.partial">일부 기업의 공시를 불러오지 못했습니다. </span><span v-if="state.result.meta.truncated">조회 상한으로 일부 기업 또는 공시를 확인하지 못했습니다. 기업을 선택해 조회해 주세요. </span><span v-if="state.result.meta.stale">이전 저장 자료가 포함됩니다.</span> <button v-if="state.result.meta.partial" type="button" class="retry-button" @click="load">다시 시도</button></p>
            <p v-if="readError" class="watch-disclosure-notice" role="alert">{{ readError }} <button type="button" class="retry-button" @click="readError = ''; load()">목록 다시 불러오기</button></p>
            <p v-if="!state.result.data.length" class="financial-message" role="status">{{ state.result.meta.watchlist_empty ? '관심기업이 없습니다. 관심기업 목록을 새로고침해 주세요.' : state.result.meta.partial || state.result.meta.truncated ? '확인한 범위에서 공시가 없습니다.' : '최근 공시가 없습니다.' }}</p>
            <ul v-else class="watch-disclosure-list"><li v-for="item in state.result.data" :key="item.rcept_no"><div class="watch-disclosure-company"><span class="disclosure-market">{{ marketName(item.corp_cls) }}</span><button type="button" class="watch-company-link" :disabled="!item.company_active" @click="$emit('select', { corp_code: item.corp_code, corp_name: item.corp_name, stock_code: item.stock_code || '' })">{{ item.corp_name }}</button><small v-if="!item.company_active">비활성</small></div><div class="watch-disclosure-body"><div><a v-if="disclosureUrl(item.rcept_no)" :href="disclosureUrl(item.rcept_no) ?? undefined" target="_blank" rel="noopener noreferrer" @click="mark(item)">{{ item.report_nm }} <span aria-label="새 창">↗</span></a><span v-else>{{ item.report_nm }}</span><span v-if="item.is_new" class="watch-new">새 공시</span></div><small>{{ item.flr_nm || '제출인 미상' }} · {{ displayDate(item.rcept_dt) }}</small></div><button type="button" class="watch-read" :disabled="item.is_read || pending.includes(item.rcept_no)" @click="mark(item)">{{ item.is_read ? '읽음' : pending.includes(item.rcept_no) ? '저장 중…' : '읽음 표시' }}</button></li></ul>
            <nav v-if="state.result.pagination.last_page > 1 || page > 1" class="disclosure-pagination" aria-label="관심기업 공시 페이지"><button type="button" :disabled="page <= 1" @click="page--">이전</button><span>{{ page }} / {{ state.result.pagination.last_page }}</span><button type="button" :disabled="page >= state.result.pagination.last_page" @click="page++">다음</button></nav>
            <p class="watch-disclosure-note">확인한 범위의 공시 {{ state.result.pagination.total }}건 · 접수번호별 읽음 상태는 계정에 저장됩니다.</p>
        </template>
    </section>
</template>
