<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import { AuthError, type AuthUser, type FieldErrors } from '../auth';

const props = defineProps<{ user: AuthUser | null; checking: boolean; account: (endpoint: 'account' | 'account/password' | 'account/delete', data: Record<string, string>) => Promise<void> }>();
const emit = defineEmits<{ login: []; deleted: [] }>();
const name = ref('');
const email = ref('');
const emailPassword = ref('');
const currentPassword = ref('');
const password = ref('');
const confirmation = ref('');
const deletePassword = ref('');
const deleteConfirmation = ref('');
const dialog = ref<HTMLDialogElement | null>(null);
const busy = ref(false);
const active = ref('');
const message = ref('');
const failed = ref(false);
const errors = ref<FieldErrors>({});

watch(() => props.user?.id, () => {
    name.value = props.user?.name ?? '';
    email.value = props.user?.email ?? '';
    emailPassword.value = currentPassword.value = password.value = confirmation.value = deletePassword.value = deleteConfirmation.value = '';
    message.value = ''; errors.value = {};
}, { immediate: true });

async function run(section: string, endpoint: 'account' | 'account/password' | 'account/delete', data: Record<string, string>) {
    if (busy.value) return;
    busy.value = true; active.value = section; message.value = ''; failed.value = false; errors.value = {};
    try {
        await props.account(endpoint, data);
        if (endpoint === 'account/delete') { dialog.value?.close(); emit('deleted'); return; }
        message.value = endpoint === 'account' ? '계정 정보를 저장했습니다.' : '비밀번호를 변경했습니다. 다른 기기에서는 다시 로그인해 주세요.';
        emailPassword.value = currentPassword.value = password.value = confirmation.value = '';
    } catch (error) {
        failed.value = true;
        if (error instanceof AuthError) { message.value = error.message; errors.value = error.errors; }
        else message.value = '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } finally { busy.value = false; }
}
async function openDelete() {
    message.value = ''; errors.value = {}; active.value = 'delete';
    dialog.value?.showModal(); await nextTick();
    dialog.value?.querySelector<HTMLInputElement>('input')?.focus();
}
function closeDelete() {
    if (busy.value) return;
    dialog.value?.close(); deletePassword.value = ''; deleteConfirmation.value = ''; message.value = ''; errors.value = {};
}
</script>

<template>
    <div class="account-page">
        <div class="page-heading"><div><div class="eyebrow"><span></span> ACCOUNT SETTINGS</div><h1>계정 관리</h1><p>계정 정보와 보안 설정을 관리합니다.</p></div></div>
        <div v-if="checking" class="panel account-gate" role="status">계정 정보를 확인하고 있습니다.</div>
        <div v-else-if="!user" class="panel account-gate"><h2>로그인이 필요합니다</h2><p>계정 설정을 확인하려면 로그인해 주세요.</p><button class="auth-submit" @click="emit('login')">로그인</button></div>
        <template v-else>
            <section class="panel account-panel" aria-labelledby="account-info-title">
                <div class="account-section-heading"><div><h2 id="account-info-title">계정 정보</h2><p>이메일을 변경하려면 현재 비밀번호를 확인합니다.</p></div><span class="subtle-badge">내 프로필</span></div>
                <form class="auth-form account-form" @submit.prevent="run('profile', 'account', { name, email, current_password: emailPassword })">
                    <label for="account-name">이름<input id="account-name" v-model="name" autocomplete="name" maxlength="255" required :aria-invalid="!!errors.name"><span v-if="active === 'profile' && errors.name" class="auth-field-error">{{ errors.name[0] }}</span></label>
                    <label for="account-email">이메일<input id="account-email" v-model="email" type="email" autocomplete="email" maxlength="255" required :aria-invalid="!!errors.email"><span v-if="active === 'profile' && errors.email" class="auth-field-error">{{ errors.email[0] }}</span></label>
                    <label v-if="email.trim().toLowerCase() !== user.email" for="account-email-password">현재 비밀번호<input id="account-email-password" v-model="emailPassword" type="password" autocomplete="current-password" required :aria-invalid="!!errors.current_password"><span v-if="active === 'profile' && errors.current_password" class="auth-field-error">{{ errors.current_password[0] }}</span></label>
                    <div v-if="active === 'profile' && message" :class="failed ? 'auth-error' : 'account-success'" :role="failed ? 'alert' : 'status'">{{ message }}</div>
                    <button class="auth-submit account-action" :disabled="busy">{{ busy && active === 'profile' ? '저장 중…' : '변경사항 저장' }}</button>
                </form>
            </section>
            <section class="panel account-panel" aria-labelledby="account-security-title">
                <div class="account-section-heading"><div><h2 id="account-security-title">비밀번호 변경</h2><p>비밀번호 변경 후 다른 기기에서 다시 로그인해야 합니다.</p></div><span class="subtle-badge">보안</span></div>
                <form class="auth-form account-form" @submit.prevent="run('password', 'account/password', { current_password: currentPassword, password, password_confirmation: confirmation })">
                    <label for="account-current">현재 비밀번호<input id="account-current" v-model="currentPassword" type="password" autocomplete="current-password" required :aria-invalid="active === 'password' && !!errors.current_password"><span v-if="active === 'password' && errors.current_password" class="auth-field-error">{{ errors.current_password[0] }}</span></label>
                    <label for="account-new">새 비밀번호<input id="account-new" v-model="password" type="password" autocomplete="new-password" required :aria-invalid="active === 'password' && !!errors.password"><span v-if="active === 'password' && errors.password" class="auth-field-error">{{ errors.password[0] }}</span><span v-else class="auth-hint">12자 이상, 영문 대소문자와 숫자 포함, 최대 72바이트</span></label>
                    <label for="account-confirm">새 비밀번호 확인<input id="account-confirm" v-model="confirmation" type="password" autocomplete="new-password" required></label>
                    <div v-if="active === 'password' && message" :class="failed ? 'auth-error' : 'account-success'" :role="failed ? 'alert' : 'status'">{{ message }}</div>
                    <button class="auth-submit account-action" :disabled="busy">{{ busy && active === 'password' ? '변경 중…' : '비밀번호 변경' }}</button>
                </form>
            </section>
            <section class="panel account-panel account-danger" aria-labelledby="account-delete-title">
                <div class="account-section-heading"><div><h2 id="account-delete-title">회원 탈퇴</h2><p>탈퇴하면 계정과 관심기업, 공시 읽음 기록이 삭제되며 복구할 수 없습니다.</p></div></div>
                <button type="button" class="account-danger-button" :disabled="busy" @click="openDelete">회원 탈퇴하기</button>
            </section>
            <dialog ref="dialog" class="auth-dialog account-delete-dialog" aria-labelledby="account-confirm-title" @cancel.prevent="closeDelete">
                <div class="auth-intro"><span class="account-danger-label">계정 삭제</span><h2 id="account-confirm-title">정말 탈퇴하시겠습니까?</h2><p>관심기업과 공시 읽음 기록을 포함한 계정 데이터가 영구 삭제됩니다. 이 작업은 되돌릴 수 없습니다.</p></div>
                <form class="auth-form" @submit.prevent="run('delete', 'account/delete', { current_password: deletePassword, confirmation: deleteConfirmation })">
                    <label for="account-delete-password">현재 비밀번호<input id="account-delete-password" v-model="deletePassword" type="password" autocomplete="current-password" required :aria-invalid="!!errors.current_password"><span v-if="errors.current_password" class="auth-field-error">{{ errors.current_password[0] }}</span></label>
                    <label for="account-delete-confirm">확인을 위해 ‘탈퇴’를 입력해 주세요<input id="account-delete-confirm" v-model="deleteConfirmation" autocomplete="off" required :aria-invalid="!!errors.confirmation"><span v-if="errors.confirmation" class="auth-field-error">{{ errors.confirmation[0] }}</span></label>
                    <div v-if="active === 'delete' && message" class="auth-error" role="alert">{{ message }}</div>
                    <div class="account-dialog-actions"><button type="button" class="account-cancel" :disabled="busy" @click="closeDelete">취소</button><button class="account-danger-button" :disabled="busy || deleteConfirmation !== '탈퇴'">{{ busy ? '처리 중…' : '탈퇴 확인' }}</button></div>
                </form>
            </dialog>
        </template>
    </div>
</template>
