<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { AuthError, type AuthUser } from '../auth';
import { adminRequest } from '../admin';
import AdminFinancialAutomation from './AdminFinancialAutomation.vue';
import '../../css/admin.css';

type Member = { id: number; name: string; email: string; is_admin: boolean; is_suspended: boolean; created_at: string; watchlist_count: number };
type Activity = { id: number; actor_id: number | null; target_id: number; action: string; reason: string | null; created_at: string };
const props = defineProps<{ user: AuthUser | null; checking: boolean }>();
const emit = defineEmits<{ 'refresh-auth': [] }>();
const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content ?? '';
const csrf = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
const tab = ref<'dashboard' | 'users' | 'activities' | 'financial-automation'>('dashboard');
const data = ref<any>(null);
const detail = ref<Member | null>(null);
const target = ref<Member | null>(null);
const dialog = ref<HTMLDialogElement | null>(null);
const reason = ref('');
const search = ref('');
const status = ref('');
const sort = ref('newest');
const applied = ref({ search: '', status: '', sort: 'newest' });
const page = ref(1);
const loading = ref(false);
const detailLoading = ref(false);
const selectedId = ref<number | null>(null);
const saving = ref(false);
const error = ref('');
const success = ref('');
const editName = ref('');
const editEmail = ref('');
const editPassword = ref('');
const actionDialog = ref<HTMLDialogElement | null>(null);
const action = ref<'role' | 'delete' | 'reset'>('role');
const adminPassword = ref('');
let generation = 0;
let detailGeneration = 0;
onMounted(() => window.addEventListener('popstate', restoreState));
onBeforeUnmount(() => { generation++; detailGeneration++; window.removeEventListener('popstate', restoreState); });
function clearDetail() { detailGeneration++; selectedId.value = null; detail.value = null; detailLoading.value = false; }
function saveState(replace = false) {
    if (!props.user?.is_admin) return;
    const key = crypto.randomUUID();
    try {
        sessionStorage.setItem('admin-state:' + key, JSON.stringify({ userId: props.user.id, ...applied.value, detail: selectedId.value }));
    } catch { /* The URL still preserves non-sensitive navigation. */ }
    const url = new URL(location.href);
    url.searchParams.set('admin_tab', tab.value);
    if (tab.value !== 'dashboard' && page.value > 1) url.searchParams.set('admin_page', String(page.value));
    else url.searchParams.delete('admin_page');
    history[replace ? 'replaceState' : 'pushState']({ ...(history.state ?? {}), adminStateKey: key }, '', url);
}
function restoreState() {
    if (!props.user?.is_admin || new URL(location.href).searchParams.get('view') !== 'admin') return;
    const url = new URL(location.href);
    const nextTab = url.searchParams.get('admin_tab');
    tab.value = nextTab === 'users' || nextTab === 'activities' || nextTab === 'financial-automation' ? nextTab : 'dashboard';
    const rawPage = url.searchParams.get('admin_page') ?? '1';
    page.value = /^[1-9]\d{0,5}$/.test(rawPage) ? Number(rawPage) : 1;
    let state: any = null;
    try { state = JSON.parse(sessionStorage.getItem('admin-state:' + history.state?.adminStateKey) ?? 'null'); } catch { /* Ignore invalid session state. */ }
    const owned = state?.userId === props.user.id;
    search.value = owned && typeof state.search === 'string' ? state.search.slice(0, 100) : '';
    status.value = owned && ['active', 'suspended'].includes(state.status) ? state.status : '';
    sort.value = owned && ['newest', 'oldest', 'name'].includes(state.sort) ? state.sort : 'newest';
    applied.value = { search: search.value, status: status.value, sort: sort.value };
    const detailId = owned && tab.value === 'users' && Number.isSafeInteger(state.detail) && state.detail > 0 ? state.detail : null;
    success.value = ''; error.value = ''; target.value = null; reason.value = '';
    if (dialog.value?.open) dialog.value.close();
    void load(detailId);
}
function label(action: string) {
    return ({ suspend: '계정 정지', restore: '정지 해제', grant_admin: '관리자 부여', revoke_admin: '관리자 회수', update_user: '회원 정보 수정', delete_user: '회원 삭제', password_reset_mail: '비밀번호 재설정 메일', financial_register: '수집 작업 등록', financial_pause: '수집 일시정지', financial_resume: '수집 재개', financial_discovery_resume: '기업별 수집 재개' } as Record<string, string>)[action] ?? action;
}
function report(e: unknown) {
    error.value = e instanceof AuthError ? e.message : '요청을 처리하지 못했습니다.';
    if (e instanceof AuthError && (e.status === 401 || e.status === 403)) {
        generation++; clearDetail(); loading.value = false; data.value = null; emit('refresh-auth');
    }
}
async function load(detailId: number | null = null) {
    if (!props.user?.is_admin) return;
    if (tab.value === 'financial-automation') { generation++; clearDetail(); data.value = null; loading.value = false; error.value = ''; return; }
    const current = ++generation;
    clearDetail(); loading.value = true; error.value = ''; data.value = null;
    try {
        const params: Record<string, string> = tab.value === 'users' ? { ...applied.value, page: String(page.value) } : tab.value === 'activities' ? { page: String(page.value) } : {};
        const result = await adminRequest(base, tab.value, csrf(), params);
        if (current === generation) {
            data.value = result;
            if (detailId && tab.value === 'users' && result.data?.some((member: Member) => member.id === detailId)) void show(detailId, false);
        }
    } catch (e) { if (current === generation) report(e); }
    finally { if (current === generation) loading.value = false; }
}
function changeTab(next: typeof tab.value) { search.value = applied.value.search; status.value = applied.value.status; sort.value = applied.value.sort; tab.value = next; page.value = 1; success.value = ''; clearDetail(); saveState(); void load(); }
function filter() { applied.value = { search: search.value, status: status.value, sort: sort.value }; page.value = 1; success.value = ''; clearDetail(); saveState(); void load(); }
function resetFilters() { search.value = ''; status.value = ''; sort.value = 'newest'; filter(); }
function turn(next: number) { page.value = next; clearDetail(); saveState(); void load(); }
async function show(id: number, record = true) {
    if (selectedId.value === id) { clearDetail(); if (record) saveState(); return; }
    const current = ++detailGeneration;
    selectedId.value = id; detailLoading.value = true; error.value = ''; detail.value = null;
    if (record) saveState();
    try { const result = await adminRequest(base, `users/${id}`, csrf()); if (current === detailGeneration) { detail.value = result.user; editName.value = result.user.name; editEmail.value = result.user.email; } }
    catch (e) { if (current === detailGeneration) report(e); }
    finally { if (current === detailGeneration) detailLoading.value = false; }
}
function showRetry() { const id = selectedId.value; if (id !== null) { clearDetail(); void show(id); } }
async function updateMember() {
    if (!detail.value || saving.value) return;
    const id = detail.value.id; saving.value = true; error.value = '';
    try { await adminRequest(base, `users/${id}`, csrf(), {}, { name: editName.value, email: editEmail.value, current_password: editPassword.value }); editPassword.value = ''; success.value = '회원 정보를 수정했습니다.'; await load(id); }
    catch (e) { report(e); } finally { saving.value = false; }
}
function openAction(next: 'role' | 'delete' | 'reset') { action.value = next; adminPassword.value = ''; error.value = ''; actionDialog.value?.showModal(); }
async function submitAction() {
    if (!detail.value || saving.value) return;
    const id = detail.value.id; saving.value = true; error.value = '';
    try {
        if (action.value === 'role') await adminRequest(base, `users/${id}/role`, csrf(), {}, { is_admin: !detail.value.is_admin, current_password: adminPassword.value });
        else if (action.value === 'reset') await adminRequest(base, `users/${id}/password-reset`, csrf(), {}, { current_password: adminPassword.value });
        else await adminRequest(base, `users/${id}`, csrf(), {}, { confirmation: '삭제', current_password: adminPassword.value }, fetch, 'DELETE');
        const keep = action.value !== 'delete' ? id : null;
        actionDialog.value?.close(); adminPassword.value = ''; success.value = action.value === 'role' ? '회원 권한을 변경했습니다.' : action.value === 'reset' ? '비밀번호 재설정 메일을 보냈습니다.' : '회원을 삭제했습니다.';
        if (!keep) { clearDetail(); saveState(true); }
        await load(keep);
    } catch (e) { report(e); } finally { saving.value = false; }
}
function confirm(member: Member) { target.value = member; reason.value = ''; error.value = ''; dialog.value?.showModal(); }
async function save() {
    if (!target.value || saving.value) return;
    saving.value = true; error.value = '';
    try {
        await adminRequest(base, `users/${target.value.id}/status`, csrf(), {}, { suspended: !target.value.is_suspended, reason: reason.value.trim() });
        dialog.value?.close(); target.value = null; success.value = '회원 상태를 변경했습니다.'; await load();
    } catch (e) { report(e); }
    finally { saving.value = false; }
}
watch([() => props.user?.id, () => props.user?.is_admin], () => {
    generation++; clearDetail(); data.value = null; loading.value = false;
    if (props.user?.is_admin) restoreState();
}, { immediate: true });
</script>

<template>
    <div class="admin-page">
        <div class="page-heading"><div><div class="eyebrow"><span></span> ADMINISTRATION</div><h1>관리자 센터</h1><p>회원 관리, 재무정보 수집 현황 및 관리자 활동을 확인합니다.</p></div></div>
        <div v-if="checking" class="panel admin-panel" role="status">권한을 확인하고 있습니다.</div>
        <div v-else-if="!user?.is_admin" class="panel admin-panel">관리자만 접근할 수 있습니다.</div>
        <template v-else>
            <nav class="admin-tabs" aria-label="관리자 메뉴"><button v-for="item in (['dashboard', 'users', 'financial-automation', 'activities'] as const)" :key="item" :class="{ active: tab === item }" :aria-current="tab === item ? 'page' : undefined" @click="changeTab(item)">{{ item === 'dashboard' ? '현황' : item === 'users' ? '회원 관리' : item === 'financial-automation' ? '재무정보 수집' : '활동 기록' }}</button></nav>
            <AdminFinancialAutomation v-if="tab === 'financial-automation'" :base="base" :token="csrf()" @refresh-auth="emit('refresh-auth')" />
            <div v-if="success" class="account-success admin-message" role="status">{{ success }}</div>
            <div v-if="error && !target" class="auth-error admin-message" role="alert">{{ error }} <button type="button" class="admin-button" @click="selectedId !== null ? showRetry() : load()">다시 시도</button></div>
            <div v-if="loading" class="panel admin-panel" role="status">불러오는 중입니다…</div>
            <template v-if="data && !loading">
                <template v-if="tab === 'dashboard'">
                    <div class="admin-stats">
                        <div class="panel admin-panel admin-stat admin-stat-total"><span>전체 회원</span><strong>{{ data.total }}<small>명</small></strong><p>가입한 전체 회원</p></div>
                        <div class="panel admin-panel admin-stat admin-stat-active"><span>정상 회원</span><strong>{{ data.active }}<small>명</small></strong><p>이용 가능한 회원</p></div>
                        <div class="panel admin-panel admin-stat admin-stat-suspended"><span>정지 회원</span><strong>{{ data.suspended }}<small>명</small></strong><p>이용이 정지된 회원</p></div>
                    </div>
                    <section class="panel admin-panel"><div class="admin-title"><div><h2>최근 가입 회원</h2><p>최근 가입한 회원을 확인합니다.</p></div><button class="admin-button admin-button-primary" @click="changeTab('users')">회원 관리 →</button></div>
                        <p v-if="!data.recent.length" class="admin-empty">가입한 회원이 없습니다.</p>
                        <ul v-else class="admin-recent"><li v-for="member in data.recent" :key="member.id"><strong>{{ member.name }}</strong><span>{{ member.email }}</span><time>{{ member.created_at?.slice(0, 10) || '—' }}</time></li></ul>
                    </section>
                </template>
                <template v-else-if="tab === 'users'">
                    <section class="panel admin-panel"><form class="admin-filters" @submit.prevent="filter">
                        <label class="admin-search">이름 또는 이메일<input v-model="search" maxlength="100" placeholder="검색어 입력"></label>
                        <label>상태<select v-model="status"><option value="">전체</option><option value="active">정상</option><option value="suspended">정지</option></select></label>
                        <label>정렬<select v-model="sort"><option value="newest">최신순</option><option value="oldest">가입순</option><option value="name">이름순</option></select></label>
                        <div class="admin-filter-actions"><button type="submit" class="admin-button admin-button-primary">검색</button><button type="button" class="admin-button" @click="resetFilters">초기화</button></div>
                    </form></section>
                    <section class="panel admin-panel admin-members"><div class="admin-title"><div><h2>회원 목록</h2><p>검색 결과 <strong>{{ data.total }}</strong>명</p></div></div>
                        <p v-if="!data.data.length" class="admin-empty">검색 결과가 없습니다.</p>
                        <div v-else class="admin-table" role="table" aria-label="회원 목록">
                            <div class="admin-table-head" role="row"><span role="columnheader">회원명</span><span role="columnheader">이메일</span><span role="columnheader">권한</span><span role="columnheader">상태</span><span role="columnheader">가입일</span><span role="columnheader">관심기업</span><span role="columnheader">관리</span></div>
                            <div v-for="member in data.data as Member[]" :key="member.id" class="admin-member-group" :class="{ 'is-selected': selectedId === member.id }">
                                <div class="admin-member-row" role="row">
                                    <span role="cell" data-label="회원명"><strong>{{ member.name }}</strong></span><span role="cell" data-label="이메일">{{ member.email }}</span>
                                    <span role="cell" data-label="권한"><span class="admin-badge" :class="member.is_admin ? 'admin-badge-admin' : 'admin-badge-member'">{{ member.is_admin ? '관리자' : '일반 회원' }}</span></span>
                                    <span role="cell" data-label="상태"><span class="admin-badge" :class="member.is_suspended ? 'admin-badge-suspended' : 'admin-badge-active'">{{ member.is_suspended ? '정지' : '정상' }}</span></span>
                                    <span role="cell" data-label="가입일">{{ member.created_at?.slice(0, 10) || '—' }}</span><span role="cell" data-label="관심기업">{{ member.watchlist_count }}개</span>
                                    <span role="cell" class="admin-row-actions"><button class="admin-button admin-button-detail" :aria-expanded="selectedId === member.id" :aria-controls="'admin-detail-' + member.id" @click="show(member.id)">{{ selectedId === member.id ? '상세 접기' : '상세' }}</button><button v-if="!member.is_admin" class="admin-button" :class="member.is_suspended ? 'admin-button-restore' : 'admin-button-danger'" @click="confirm(member)">{{ member.is_suspended ? '정지 해제' : '계정 정지' }}</button></span>
                                </div>
                                <div v-if="selectedId === member.id" :id="'admin-detail-' + member.id" class="admin-detail">
                                    <div v-if="detailLoading" role="status">회원 상세를 불러오는 중입니다…</div>
                                    <template v-else-if="detail"><div class="admin-detail-title"><strong>회원 상세 #{{ detail.id }}</strong></div>
                                        <dl><div><dt>회원명</dt><dd>{{ detail.name }}</dd></div><div><dt>이메일</dt><dd>{{ detail.email }}</dd></div><div><dt>권한</dt><dd>{{ detail.is_admin ? '관리자' : '일반 회원' }}</dd></div><div><dt>상태</dt><dd>{{ detail.is_suspended ? '정지' : '정상' }}</dd></div><div><dt>가입일</dt><dd>{{ detail.created_at?.slice(0, 10) || '—' }}</dd></div><div><dt>관심기업</dt><dd>{{ detail.watchlist_count }}개</dd></div></dl>
                                        
                                        <section class="admin-detail-section">
                                            <h3>회원 정보 수정</h3>
                                            <form class="auth-form admin-edit-form" @submit.prevent="updateMember">
                                                <label>
                                                    회원 이름
                                                    <input v-model="editName" required maxlength="255">
                                                </label>
                                                <label>
                                                    회원 이메일
                                                    <input v-model="editEmail" type="email" required maxlength="255">
                                                </label>
                                                <label>
                                                    관리자 비밀번호
                                                    <input v-model="editPassword" type="password" autocomplete="current-password" required>
                                                </label>
                                                <div class="admin-edit-actions">
                                                    <button type="submit" class="admin-button admin-button-primary" :disabled="saving">정보 저장</button>
                                                </div>
                                            </form>
                                        </section>

                                        <section class="admin-detail-section">
                                            <h3>비밀번호 관리</h3>
                                            <div class="admin-detail-actions">
                                                <button type="button" class="admin-button" :disabled="saving || detail.is_suspended" @click="openAction('reset')">비밀번호 재설정 메일</button>
                                            </div>
                                        </section>

                                        <section v-if="detail.id !== user?.id" class="admin-detail-section">
                                            <h3>권한 및 계정 관리</h3>
                                            <div class="admin-detail-actions">
                                                <button type="button" class="admin-button" :disabled="saving" @click="openAction('role')">{{ detail.is_admin ? '관리자 권한 회수' : '관리자 권한 부여' }}</button>
                                                <button type="button" class="admin-button admin-button-danger" :disabled="saving" @click="openAction('delete')">회원 삭제</button>
                                            </div>
                                        </section>

                                    </template>
                                </div>
                            </div>
                        </div>
                    </section>
                </template>
                <section v-else class="panel admin-panel"><div class="admin-title"><div><h2>활동 기록</h2><p>관리자 계정의 처리 내역입니다.</p></div></div><p v-if="!data.data.length" class="admin-empty">관리 활동 기록이 없습니다.</p>
                    <div v-if="data.data.length" class="admin-activity-head">
                        <span>처리 유형</span>
                        <span>처리자</span>
                        <span>대상</span>
                        <span>처리 일시</span>
                        <span>사유</span>
                    </div>
                    <div v-for="entry in data.data as Activity[]" :key="entry.id" class="admin-activity"><span class="admin-badge" :class="'admin-action-' + entry.action">{{ label(entry.action) }}</span><dl><div><dt>처리자</dt><dd>{{ entry.actor_id ? '#' + entry.actor_id : '기록 없음' }}</dd></div><div><dt>대상</dt><dd>{{ entry.action.startsWith('financial_') ? '수집 작업 ' : '회원 ' }}#{{ entry.target_id }}</dd></div><div><dt>처리 일시</dt><dd>{{ entry.created_at }}</dd></div><div v-if="entry.reason"><dt>사유</dt><dd>{{ entry.reason }}</dd></div></dl></div>
                </section>
                <div v-if="tab !== 'dashboard' && data.last_page > 1" class="admin-pagination"><button class="admin-button" :disabled="page <= 1" @click="turn(page - 1)">이전</button><span>{{ data.current_page }} / {{ data.last_page }}</span><button class="admin-button" :disabled="page >= data.last_page" @click="turn(page + 1)">다음</button></div>
            </template>
            <dialog ref="dialog" class="auth-dialog admin-dialog" aria-labelledby="admin-confirm-title" @cancel.prevent="!saving && dialog?.close()" @close="target = null">
                <div class="auth-intro"><h2 id="admin-confirm-title">{{ target?.is_suspended ? '계정 정지 해제' : '계정 정지' }}</h2><p><strong>{{ target?.name }}</strong> ({{ target?.email }}) 계정을 {{ target?.is_suspended ? '정상 상태로 변경합니다.' : '정지합니다. 정지하면 현재 로그인 세션이 차단됩니다.' }}</p></div>
                <form class="auth-form" @submit.prevent="save"><label for="admin-reason">처리 사유<input id="admin-reason" v-model="reason" minlength="2" maxlength="500" required><span class="auth-hint">비밀번호나 민감한 개인정보는 입력하지 마세요.</span></label><p v-if="error" class="auth-error" role="alert">{{ error }}</p><div class="account-dialog-actions"><button type="button" class="admin-button" :disabled="saving" @click="dialog?.close(); target = null">취소</button><button class="admin-button" :class="target?.is_suspended ? 'admin-button-restore-solid' : 'admin-button-danger-solid'" :disabled="saving || reason.trim().length < 2">{{ saving ? '처리 중…' : target?.is_suspended ? '정지 해제 확인' : '계정 정지 확인' }}</button></div></form>
            </dialog>
            <dialog ref="actionDialog" class="auth-dialog admin-dialog" aria-labelledby="admin-action-title" @cancel.prevent="!saving && actionDialog?.close()" @close="adminPassword = ''">
                <h2 id="admin-action-title">{{ action === 'role' ? '회원 권한 변경' : action === 'reset' ? '비밀번호 재설정 메일' : '회원 삭제' }}</h2>
                <p>{{ detail?.name }} ({{ detail?.email }}) {{ action === 'role' ? (detail?.is_admin ? '관리자 권한을 회수합니다.' : '관리자 권한을 부여합니다.') : action === 'reset' ? '회원에게 재설정 링크를 보냅니다.' : '회원을 삭제합니다. 삭제한 데이터는 복구할 수 없습니다.' }}</p>
                <form class="auth-form" @submit.prevent="submitAction"><label>관리자 비밀번호<input v-model="adminPassword" type="password" autocomplete="current-password" required></label><p v-if="error" class="auth-error" role="alert">{{ error }}</p><div class="account-dialog-actions"><button type="button" class="admin-button" :disabled="saving" @click="actionDialog?.close()">취소</button><button class="admin-button admin-button-danger-solid" :disabled="saving">{{ saving ? '처리 중…' : '확인' }}</button></div></form>
            </dialog>
        </template>
    </div>
</template>
