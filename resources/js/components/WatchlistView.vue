<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { WatchlistCompany } from '../useWatchlist';
import type { Company } from '../company';
import AppIcon from './AppIcon.vue';
import WatchlistDisclosures from './WatchlistDisclosures.vue';
import '../../css/watchlist-groups.css';

type Group = { id: number; name: string };
const props = defineProps<{ authenticated: boolean; userId: number | null; ready: boolean; checking: boolean; companies: WatchlistCompany[]; loading: boolean; error: string; pending: string[] }>();
const emit = defineEmits<{ login: []; select: [company: Company]; remove: [company: WatchlistCompany]; retry: [] }>();
const groups = ref<Group[]>([]);
const selected = ref<'all' | 'ungrouped' | number>('all');
const groupsReady = ref(false);
function readGroup() {
    const raw = new URL(location.href).searchParams.get('watch_group');
    if (!raw) return 'all';
    if (raw === 'ungrouped') return raw;
    if (/^[1-9]\d*$/.test(raw) && Number.isSafeInteger(Number(raw))) return Number(raw);
    return 'invalid';
}
function writeGroup(value: typeof selected.value, replace = false) {
    const url = new URL(location.href);
    if (value === 'all') url.searchParams.delete('watch_group');
    else url.searchParams.set('watch_group', String(value));
    if (url.href !== location.href) history[replace ? 'replaceState' : 'pushState']({}, '', url);
}
function restoreGroup() {
    const value = readGroup();
    if (typeof value === 'number' && !groupsReady.value) { selected.value = value; return; }
    const valid = value === 'all' || value === 'ungrouped' || (typeof value === 'number' && groups.value.some(g => g.id === value));
    selected.value = valid ? value as typeof selected.value : 'all';
    if (!valid) writeGroup('all', true);
    checked.value = []; edit.value = null;
}
function chooseGroup(value: typeof selected.value) {
    if (value === selected.value) return;
    selected.value = value; checked.value = []; edit.value = null; writeGroup(value);
}
onMounted(() => { restoreGroup(); window.addEventListener('popstate', restoreGroup); });
const groupLoading = ref(false);
const groupLoadFailed = ref(false);
const groupError = ref('');
const busy = ref(false);
const edit = ref<'create' | 'rename' | null>(null);
const name = ref('');
const checked = ref<string[]>([]);
const destination = ref('');
let generation = 0;
onBeforeUnmount(() => { generation++; window.removeEventListener('popstate', restoreGroup); });
const visible = computed(() => selected.value === 'all' ? props.companies : props.companies.filter(c => selected.value === 'ungrouped' ? c.group_id == null : c.group_id === selected.value));
watch([selected, () => props.companies], () => { checked.value = []; });
const allChecked = computed(() => visible.value.length > 0 && visible.value.every(c => checked.value.includes(c.corp_code)));
function selectAll() { checked.value = allChecked.value ? [] : visible.value.map(c => c.corp_code); }
async function bulk(action: 'move' | 'remove') {
    if (busy.value || !checked.value.length) return;
    if (action === 'remove' && !window.confirm(`선택한 ${checked.value.length}개 기업을 관심기업에서 해제하시겠습니까?`)) return;
    const current = generation; busy.value = true; groupError.value = '';
    try {
        await request('watchlist/bulk', 'POST', { action, companies: checked.value, ...(action === 'move' ? { group_id: destination.value ? Number(destination.value) : null } : {}) });
        if (current === generation) { checked.value = []; emit('retry'); }
    } catch (e) { if (current === generation) groupError.value = e instanceof Error ? e.message : '일괄 작업에 실패했습니다.'; }
    finally { if (current === generation) busy.value = false; }
}
function compare() {
    const url = new URL(window.location.href);
    url.searchParams.set('view', 'compare'); url.searchParams.set('compare_codes', checked.value.join(','));
    window.location.assign(url.href);
}
const count = (id: number | null) => props.companies.filter(c => (c.group_id ?? null) === id).length;
const selectedGroup = computed(() => groups.value.find(g => g.id === selected.value));
async function request(path: string, method = 'GET', body?: object) {
    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content;
    if (!base || !token) throw new Error('설정을 확인할 수 없습니다.');
    const response = await fetch(new URL('api/' + path, base), { method, credentials: 'same-origin', cache: 'no-store',
        headers: { Accept: 'application/json', ...(method !== 'GET' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token } : {}) },
        ...(body ? { body: JSON.stringify(body) } : {}) });
    const data = await response.json().catch(() => ({}));
    if (response.status === 401) { emit('retry'); throw new Error('로그인 세션이 만료되었습니다.'); }
    if (response.status === 422) throw new Error(data.errors?.name?.[0] || '입력 내용을 확인해 주세요.');
    if (!response.ok) throw new Error('그룹 요청을 처리하지 못했습니다. 다시 시도해 주세요.');
    return data;
}
async function loadGroups() {
    if (!props.userId) return;
    const current = generation;
    groupLoading.value = true; groupLoadFailed.value = false; groupError.value = '';
    try { const data = await request('watchlist-groups'); if (current === generation) { groups.value = data.groups; groupsReady.value = true; restoreGroup(); } }
    catch (e) { if (current === generation) { groupLoadFailed.value = true; groupError.value = e instanceof Error ? e.message : '그룹을 불러오지 못했습니다.'; } }
    finally { if (current === generation) groupLoading.value = false; }
}
watch(() => props.userId, id => {
    generation++; groups.value = []; groupsReady.value = false; groupError.value = ''; groupLoading.value = false; groupLoadFailed.value = false; busy.value = false; edit.value = null; name.value = '';
    if (id) void loadGroups();
}, { immediate: true });
function startEdit(mode: 'create' | 'rename') { edit.value = mode; name.value = mode === 'rename' ? selectedGroup.value?.name ?? '' : ''; groupError.value = ''; }
async function saveGroup() {
    if (busy.value || !edit.value) return;
    const current = generation, mode = edit.value, id = selectedGroup.value?.id;
    busy.value = true; groupError.value = '';
    try {
        const data = await request(mode === 'create' ? 'watchlist-groups' : 'watchlist-groups/' + id, mode === 'create' ? 'POST' : 'PATCH', { name: name.value.trim() });
        if (current !== generation) return;
        if (mode === 'create') { groups.value = [...groups.value, data.group]; chooseGroup(data.group.id); }
        else groups.value = groups.value.map(g => g.id === id ? data.group : g);
        edit.value = null; name.value = '';
    } catch (e) { if (current === generation) groupError.value = e instanceof Error ? e.message : '그룹을 저장하지 못했습니다.'; }
    finally { if (current === generation) busy.value = false; }
}
async function deleteGroup() {
    const group = selectedGroup.value;
    if (!group || busy.value || !window.confirm(`'${group.name}' 그룹을 삭제하시겠습니까? 소속 기업은 미분류로 이동합니다.`)) return;
    const current = generation; busy.value = true; groupError.value = '';
    try {
        await request('watchlist-groups/' + group.id, 'DELETE');
        if (current !== generation) return;
        groups.value = groups.value.filter(g => g.id !== group.id); if (selected.value === group.id) { selected.value = 'all'; writeGroup('all', true); } edit.value = null; emit('retry');
    } catch (e) { if (current === generation) groupError.value = e instanceof Error ? e.message : '그룹을 삭제하지 못했습니다.'; }
    finally { if (current === generation) busy.value = false; }
}
async function move(company: WatchlistCompany, event: Event) {
    const element = event.target as HTMLSelectElement;
    const id = element.value ? Number(element.value) : null;
    const current = generation; busy.value = true; groupError.value = '';
    try {
        await request('watchlist/' + encodeURIComponent(company.corp_code) + '/group', 'PATCH', { group_id: id });
        if (current === generation) emit('retry');
    } catch (e) {
        if (current === generation) { element.value = String(company.group_id ?? ''); groupError.value = e instanceof Error ? e.message : '그룹을 변경하지 못했습니다.'; }
    } finally { if (current === generation) busy.value = false; }
}
</script>

<template>
    <div class="watchlist-view">
        <div class="page-heading"><div><div class="eyebrow"><span></span> WATCHLIST</div><h1>관심기업</h1><p>관심 있는 기업을 한곳에서 살펴보세요.</p></div><span v-if="authenticated" class="heading-badge">{{ companies.length }}개 기업</span></div>
        <section class="panel watchlist-panel" aria-label="관심기업 목록">
            <div v-if="checking || loading" class="watchlist-empty" role="status">관심기업을 불러오는 중입니다.</div>
            <div v-else-if="!authenticated" class="watchlist-empty"><span class="empty-icon"><AppIcon name="star" /></span><strong>로그인이 필요합니다</strong><p>로그인하고 관심기업을 저장해 보세요.</p><button class="compare-button" @click="$emit('login')">로그인</button></div>
            <div v-else-if="error && !companies.length" class="watchlist-empty" role="alert"><strong>{{ error }}</strong><button class="compare-button secondary" @click="$emit('retry')">다시 시도</button></div>
            <template v-else>
                <div class="watch-groups">
                    <div class="watch-group-header"><strong>그룹</strong><button class="watch-group-action" :disabled="busy || groupLoading" @click="startEdit('create')">+ 그룹 만들기</button></div>
                    <p v-if="groupLoading" role="status">그룹을 불러오는 중입니다.</p>
                    <template v-else>
                        <nav class="watch-group-tabs" aria-label="관심기업 그룹">
                            <button :aria-pressed="selected === 'all'" @click="chooseGroup('all')">전체 <span>{{ companies.length }}</span></button>
                            <button :aria-pressed="selected === 'ungrouped'" @click="chooseGroup('ungrouped')">미분류 <span>{{ count(null) }}</span></button>
                            <button v-for="group in groups" :key="group.id" :aria-pressed="selected === group.id" @click="chooseGroup(group.id)">{{ group.name }} <span>{{ count(group.id) }}</span></button>
                        </nav>
                        <div v-if="selectedGroup" class="watch-group-manage"><strong>{{ selectedGroup.name }}</strong><button class="watch-group-action" :disabled="busy" @click="startEdit('rename')">이름 변경</button><button class="watch-group-action watch-group-delete" :disabled="busy" @click="deleteGroup">삭제</button></div>
                        <form v-if="edit" class="watch-group-form" @submit.prevent="saveGroup"><label for="watch-group-name">{{ edit === 'create' ? '새 그룹 이름' : '그룹 이름 변경' }}</label><input id="watch-group-name" v-model="name" maxlength="60" required placeholder="그룹 이름"><button class="watch-group-action watch-group-save" :disabled="busy || !name.trim()">저장</button><button type="button" class="watch-group-action" :disabled="busy" @click="edit = null">취소</button></form>
                    </template>
                    <p v-if="groupError" class="watchlist-error" role="alert">{{ groupError }} <button v-if="groupLoadFailed" class="retry-button" @click="loadGroups">다시 불러오기</button></p>
                </div>
                <p v-if="error" class="watchlist-error" role="alert">{{ error }} <button class="retry-button" @click="$emit('retry')">다시 불러오기</button></p>
                <div v-if="visible.length" class="watch-bulk">
                    <label><input type="checkbox" :checked="allChecked" :disabled="busy" @change="selectAll"> 현재 목록 전체 선택</label>
                    <span>{{ checked.length }}개 선택</span>
                    <select v-model="destination" aria-label="일괄 이동할 그룹" :disabled="busy || groupLoadFailed"><option value="">미분류</option><option v-for="group in groups" :key="group.id" :value="String(group.id)">{{ group.name }}</option></select>
                    <button class="watch-group-action" :disabled="busy || !checked.length || groupLoadFailed" @click="bulk('move')">이동</button>
                    <button class="watch-group-action watch-group-delete" :disabled="busy || !checked.length" @click="bulk('remove')">선택 삭제</button>
                    <button class="watch-group-action" :disabled="checked.length < 2 || checked.length > 3 || busy" @click="compare">기업 비교</button>
                    <small>비교는 2~3개 기업을 선택하세요.</small>
                </div>
                <div v-if="!visible.length" class="watchlist-empty"><span class="empty-icon"><AppIcon name="star" /></span><strong>{{ companies.length ? '이 그룹에 관심기업이 없습니다' : '아직 등록한 관심기업이 없습니다' }}</strong><p>{{ companies.length ? '기업의 그룹 선택 메뉴에서 이동할 수 있습니다.' : '기업을 검색한 뒤 상세 화면에서 관심기업으로 등록해 보세요.' }}</p></div>
                <ul v-else class="watchlist-list"><li v-for="company in visible" :key="company.corp_code"><input v-model="checked" type="checkbox" :value="company.corp_code" :disabled="busy" :aria-label="company.corp_name + ' 선택'"><div class="watchlist-company-wrap"><span class="watchlist-icon"><AppIcon name="star" :size="18" /></span><button class="watchlist-company" @click="$emit('select', company)"><span><strong>{{ company.corp_name }}</strong><small>{{ company.stock_code || company.corp_code }} <span v-if="!company.is_active"> · 비활성</span></small></span></button></div><div class="watch-company-actions"><select :value="company.group_id ?? ''" :disabled="busy || groupLoading || groupLoadFailed" :aria-label="`${company.corp_name} 그룹`" @change="move(company, $event)"><option value="">미분류</option><option v-for="group in groups" :key="group.id" :value="group.id">{{ group.name }}</option></select><button class="watchlist-remove" :disabled="pending.includes(company.corp_code)" :aria-label="`${company.corp_name} 관심기업 해제`" @click="$emit('remove', company)">{{ pending.includes(company.corp_code) ? '처리 중…' : '해제' }}</button></div></li></ul>
            </template>
        </section>
        <WatchlistDisclosures v-if="authenticated && !checking && ready && visible.length" :user-id="userId" :companies="visible" :group="selected === 'all' ? '' : String(selected)" :ready="ready" @select="$emit('select', $event)" />
    </div>
</template>
