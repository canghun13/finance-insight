<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { AuthError, type AuthUser } from '../auth';
import { adminRequest } from '../admin';

type Member = { id: number; name: string; email: string; is_admin: boolean; is_suspended: boolean; created_at: string; watchlist_count: number };
type Activity = { id: number; actor_id: number | null; target_id: number; action: string; reason: string | null; created_at: string };
const props = defineProps<{ user: AuthUser | null; checking: boolean }>();
const emit = defineEmits<{ 'refresh-auth': [] }>();
const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content ?? '';
const csrf = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
const tab = ref<'dashboard' | 'users' | 'activities'>('dashboard');
const data = ref<any>(null);
const detail = ref<Member | null>(null);
const target = ref<Member | null>(null);
const dialog = ref<HTMLDialogElement | null>(null);
const reason = ref('');
const search = ref('');
const status = ref('');
const sort = ref('newest');
const page = ref(1);
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const success = ref('');
let generation = 0;
onBeforeUnmount(() => { generation++; });
function label(action: string) {
    return ({ suspend: '계정 정지', restore: '정지 해제', grant_admin: '관리자 부여', revoke_admin: '관리자 회수' } as Record<string, string>)[action] ?? action;
}
function report(e: unknown) {
    error.value = e instanceof AuthError ? e.message : '요청을 처리하지 못했습니다.';
    if (e instanceof AuthError && (e.status === 401 || e.status === 403)) {
        data.value = null; detail.value = null; emit('refresh-auth');
    }
}
async function load() {
    if (!props.user?.is_admin) return;
    const current = ++generation;
    loading.value = true; error.value = ''; data.value = null; detail.value = null;
    try {
        const params: Record<string, string> = tab.value === 'users' ? { search: search.value, status: status.value, sort: sort.value, page: String(page.value) } : tab.value === 'activities' ? { page: String(page.value) } : {};
        const result = await adminRequest(base, tab.value, csrf(), params);
        if (current === generation) data.value = result;
    } catch (e) { if (current === generation) report(e); }
    finally { if (current === generation) loading.value = false; }
}
function changeTab(next: typeof tab.value) { tab.value = next; page.value = 1; success.value = ''; void load(); }
function filter() { page.value = 1; success.value = ''; void load(); }
function turn(next: number) { page.value = next; void load(); }
async function show(id: number) {
    const current = ++generation;
    loading.value = true; error.value = ''; detail.value = null;
    try { const result = await adminRequest(base, `users/${id}`, csrf()); if (current === generation) detail.value = result.user; }
    catch (e) { if (current === generation) report(e); }
    finally { if (current === generation) loading.value = false; }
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
watch(() => [props.user?.id, props.user?.is_admin], () => {
    generation++; data.value = null; detail.value = null;
    if (props.user?.is_admin) void load();
}, { immediate: true });
</script>

<template>
    <div class="admin-page">
        <div class="page-heading"><div><div class="eyebrow"><span></span> ADMINISTRATION</div><h1>관리자 센터</h1><p>회원 현황과 관리 활동을 확인합니다.</p></div></div>
        <div v-if="checking" class="panel admin-panel" role="status">권한을 확인하고 있습니다.</div>
        <div v-else-if="!user?.is_admin" class="panel admin-panel">관리자만 접근할 수 있습니다.</div>
        <template v-else>
            <nav class="admin-tabs" aria-label="관리자 메뉴"><button v-for="item in (['dashboard', 'users', 'activities'] as const)" :key="item" :class="{ active: tab === item }" :aria-current="tab === item ? 'page' : undefined" @click="changeTab(item)">{{ item === 'dashboard' ? '현황' : item === 'users' ? '회원 관리' : '활동 기록' }}</button></nav>
            <div v-if="success" class="account-success" role="status">{{ success }}</div>
            <div v-if="error && !target" class="auth-error" role="alert">{{ error }} <button type="button" @click="load">다시 시도</button></div>
            <div v-if="loading" class="panel admin-panel" role="status">불러오는 중입니다…</div>
            <template v-if="data && !loading">
                <template v-if="tab === 'dashboard'">
                    <div class="admin-stats"><div class="panel admin-panel">전체 회원<strong>{{ data.total }}</strong></div><div class="panel admin-panel">정상 회원<strong>{{ data.active }}</strong></div><div class="panel admin-panel">정지 회원<strong>{{ data.suspended }}</strong></div></div>
                    <section class="panel admin-panel"><div class="admin-title"><h2>최근 가입 회원</h2><button class="account-link" @click="changeTab('users')">회원 관리 →</button></div><p v-if="!data.recent.length">가입한 회원이 없습니다.</p><ul class="admin-list"><li v-for="member in data.recent" :key="member.id">{{ member.name }} · {{ member.email }} <span>{{ member.created_at?.slice(0, 10) }}</span></li></ul></section>
                </template>
                <template v-else-if="tab === 'users'">
                    <section class="panel admin-panel"><form class="admin-filters" @submit.prevent="filter"><label>이름 또는 이메일<input v-model="search" maxlength="100" placeholder="검색어 입력"></label><label>상태<select v-model="status"><option value="">전체</option><option value="active">정상</option><option value="suspended">정지</option></select></label><label>정렬<select v-model="sort"><option value="newest">최신순</option><option value="oldest">가입순</option><option value="name">이름순</option></select></label><button class="auth-submit">검색</button></form></section>
                    <section class="panel admin-panel"><p v-if="!data.data.length">검색 결과가 없습니다.</p><div v-for="member in data.data as Member[]" :key="member.id" class="admin-row"><div><strong>{{ member.name }}</strong> <span class="subtle-badge">{{ member.is_admin ? '관리자' : '회원' }}</span> <span class="subtle-badge">{{ member.is_suspended ? '정지' : '정상' }}</span><p>{{ member.email }} · 가입 {{ member.created_at?.slice(0, 10) }} · 관심기업 {{ member.watchlist_count }}개</p></div><div class="admin-row-actions"><button class="account-link" @click="show(member.id)">상세</button><button v-if="!member.is_admin" class="account-danger-button" @click="confirm(member)">{{ member.is_suspended ? '정지 해제' : '계정 정지' }}</button></div></div>
                        <div v-if="detail" class="admin-detail"><strong>회원 상세 #{{ detail.id }}</strong><p>{{ detail.name }} · {{ detail.email }}</p><p>가입일 {{ detail.created_at?.slice(0, 10) }} · 관심기업 {{ detail.watchlist_count }}개 · {{ detail.is_suspended ? '정지' : '정상' }} · {{ detail.is_admin ? '관리자' : '회원' }}</p><button class="account-link" @click="detail = null">닫기</button></div>
                    </section>
                </template>
                <section v-else class="panel admin-panel"><p v-if="!data.data.length">관리 활동 기록이 없습니다.</p><div v-for="entry in data.data as Activity[]" :key="entry.id" class="admin-row"><div><strong>{{ label(entry.action) }}</strong><p>처리자 {{ entry.actor_id ? '#' + entry.actor_id : '명령행' }} · 대상 #{{ entry.target_id }} · {{ entry.created_at }}</p><p v-if="entry.reason">사유: {{ entry.reason }}</p></div></div></section>
                <div v-if="tab !== 'dashboard' && data.last_page > 1" class="admin-pagination"><button :disabled="page <= 1" @click="turn(page - 1)">이전</button><span>{{ data.current_page }} / {{ data.last_page }}</span><button :disabled="page >= data.last_page" @click="turn(page + 1)">다음</button></div>
            </template>
            <dialog ref="dialog" class="auth-dialog" aria-labelledby="admin-confirm-title" @cancel.prevent="!saving && dialog?.close()" @close="target = null"><div class="auth-intro"><h2 id="admin-confirm-title">{{ target?.is_suspended ? '계정 정지 해제' : '계정 정지' }}</h2><p>{{ target?.name }}님의 계정 상태를 변경합니다. 정지 시 현재 로그인 세션이 차단됩니다.</p></div><form class="auth-form" @submit.prevent="save"><label for="admin-reason">처리 사유<input id="admin-reason" v-model="reason" minlength="2" maxlength="500" required><span class="auth-hint">비밀번호나 민감한 개인정보는 입력하지 마세요.</span></label><p v-if="error" class="auth-error" role="alert">{{ error }}</p><div class="account-dialog-actions"><button type="button" class="account-cancel" :disabled="saving" @click="dialog?.close(); target = null">취소</button><button class="account-danger-button" :disabled="saving || reason.trim().length < 2">{{ saving ? '처리 중…' : '변경 확인' }}</button></div></form></dialog>
        </template>
    </div>
</template>
