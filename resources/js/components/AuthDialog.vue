<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import { AuthError, type FieldErrors } from '../auth';
import { createBackdropClickGuard } from '../backdropClick';
import AppIcon from './AppIcon.vue';

const props = defineProps<{ initialMode: 'login' | 'register'; submit: (mode: 'login' | 'register', data: Record<string, string>) => Promise<void> }>();
const emit = defineEmits<{ close: [] }>();
const dialog = ref<HTMLDialogElement | null>(null);
const mode = ref(props.initialMode);
const name = ref('');
const email = ref('');
const password = ref('');
const confirmation = ref('');
const showPassword = ref(false);
const pending = ref(false);
const message = ref('');
const finding = ref(false);
const findMessage = ref('');
const status = ref(0);
const errors = ref<FieldErrors>({});
const backdrop = createBackdropClickGuard();
let previouslyFocused: HTMLElement | null = null;
onMounted(async () => { previouslyFocused = document.activeElement instanceof HTMLElement ? document.activeElement : null; dialog.value?.showModal(); await nextTick(); dialog.value?.querySelector<HTMLInputElement>('input')?.focus(); });
onUnmounted(() => previouslyFocused?.focus());
function switchMode() { mode.value = mode.value === 'login' ? 'register' : 'login'; message.value = ''; errors.value = {}; password.value = ''; confirmation.value = ''; }
function reload() { window.location.reload(); }
function onPointerDown(event: PointerEvent) {
    const element = dialog.value;
    if (!element) return;
    backdrop.pointerDown({ x: event.clientX, y: event.clientY }, element.getBoundingClientRect(), event.target === element, event.isPrimary && event.button === 0);
}
function onDialogClick(event: MouseEvent) {
    const element = dialog.value;
    if (!element) return;
    if (backdrop.click({ x: event.clientX, y: event.clientY }, element.getBoundingClientRect(), event.target === element) && !pending.value) emit('close');
}
async function submit() {
    if (pending.value) return;
    pending.value = true; message.value = ''; errors.value = {}; status.value = 0;
    try {
        await props.submit(mode.value, mode.value === 'register' ? { name: name.value, email: email.value, password: password.value, password_confirmation: confirmation.value } : { email: email.value, password: password.value });
        emit('close');
    } catch (error) {
        if (error instanceof AuthError) { message.value = error.message; errors.value = error.errors; status.value = error.status; }
        else message.value = '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } finally { pending.value = false; }
}
async function findPassword() {
    if (pending.value) return;
    pending.value = true; findMessage.value = '';
    try {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
        const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
        const response = await fetch(new URL('api/forgot-password', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ email: email.value }) });
        findMessage.value = response.ok ? '계정이 있다면 재설정 메일을 받을 수 있습니다. 메일이 오지 않으면 잠시 후 다시 시도해 주세요.' : response.status === 429 ? '요청이 너무 많습니다. 잠시 후 다시 시도해 주세요.' : '이메일을 확인하고 다시 시도해 주세요.';
    } catch { findMessage.value = '연결을 확인하고 다시 시도해 주세요.'; }
    finally { pending.value = false; }
}
</script>

<template>
    <dialog
        ref="dialog"
        class="auth-dialog"
        aria-labelledby="auth-title"
        @cancel.prevent="!pending && emit('close')"
        @pointerdown="onPointerDown"
        @pointercancel="backdrop.cancel"
        @click="onDialogClick"
    >
        <div class="auth-dialog-top">
            <div class="auth-brand">
                <span>FI</span> FINANCE INSIGHT
            </div>
            <button
                type="button"
                class="auth-close"
                aria-label="닫기"
                :disabled="pending"
                @click="emit('close')"
            >
                <AppIcon name="close" :size="20" />
            </button>
        </div>

        <div class="auth-intro">
            <span class="auth-kicker">
                {{ finding ? 'RESET PASSWORD' : mode === 'login' ? 'WELCOME BACK' : 'GET STARTED' }}
            </span>
            <h2 id="auth-title">
                {{ finding ? '비밀번호 찾기' : mode === 'login' ? '다시 만나서 반갑습니다' : '더 나은 투자 판단의 시작' }}
            </h2>
            <p>
                {{ finding ? '가입한 이메일로 비밀번호 재설정 링크를 보내드립니다.' : mode === 'login' ? '로그인하고 나만의 투자 인사이트를 이어가세요.' : '계정을 만들고 Finance Insight와 함께하세요.' }}
            </p>
        </div>

        <form
            v-if="finding"
            class="auth-form"
            @submit.prevent="findPassword"
        >
            <label for="recovery-email">
                가입 이메일
                <input
                    id="recovery-email"
                    v-model="email"
                    type="email"
                    maxlength="255"
                    placeholder="name@example.com"
                    required
                    autocomplete="email"
                >
            </label>

            <p
                v-if="findMessage"
                class="auth-recovery-message"
                role="status"
            >
                {{ findMessage }}
            </p>

            <button
                class="auth-submit"
                type="submit"
                :disabled="pending"
            >
                {{ pending ? '처리 중…' : '재설정 메일 요청' }}
            </button>

            <button
                type="button"
                class="auth-recovery-link"
                :disabled="pending"
                @click="finding = false; findMessage = ''"
            >
                로그인으로 돌아가기
            </button>
        </form>

        <form
            v-else
            class="auth-form"
            novalidate
            @submit.prevent="submit"
        >
            <label v-if="mode === 'register'" for="auth-name">
                이름
                <input
                    id="auth-name"
                    v-model="name"
                    autocomplete="name"
                    maxlength="255"
                    :aria-invalid="!!errors.name"
                    :aria-describedby="errors.name ? 'name-error' : undefined"
                    required
                >
                <span
                    v-if="errors.name"
                    id="name-error"
                    class="auth-field-error"
                >
                    {{ errors.name[0] }}
                </span>
            </label>

            <label for="auth-email">
                이메일
                <input
                    id="auth-email"
                    v-model="email"
                    type="email"
                    autocomplete="email"
                    maxlength="255"
                    placeholder="name@example.com"
                    :aria-invalid="!!errors.email"
                    :aria-describedby="errors.email ? 'email-error' : undefined"
                    required
                >
                <span
                    v-if="errors.email"
                    id="email-error"
                    class="auth-field-error"
                >
                    {{ errors.email[0] }}
                </span>
            </label>

            <label for="auth-password">
                비밀번호
                <span class="auth-password">
                    <input
                        id="auth-password"
                        v-model="password"
                        :type="showPassword ? 'text' : 'password'"
                        :autocomplete="mode === 'login' ? 'current-password' : 'new-password'"
                        :aria-invalid="!!errors.password"
                        :aria-describedby="errors.password ? 'password-error' : mode === 'register' ? 'password-hint' : undefined"
                        required
                    >
                    <button
                        type="button"
                        :aria-label="showPassword ? '비밀번호 숨기기' : '비밀번호 표시'"
                        :aria-pressed="showPassword"
                        @click="showPassword = !showPassword"
                    >
                        {{ showPassword ? '숨기기' : '표시' }}
                    </button>
                </span>

                <span
                    v-if="errors.password"
                    id="password-error"
                    class="auth-field-error"
                >
                    {{ errors.password[0] }}
                </span>

                <span
                    v-else-if="mode === 'register'"
                    id="password-hint"
                    class="auth-hint"
                >
                    12자 이상, 영문 대소문자와 숫자를 포함해 주세요. (최대 72바이트)
                </span>
            </label>

            <label
                v-if="mode === 'register'"
                for="auth-confirmation"
            >
                비밀번호 확인
                <input
                    id="auth-confirmation"
                    v-model="confirmation"
                    :type="showPassword ? 'text' : 'password'"
                    autocomplete="new-password"
                    required
                >
            </label>

            <div
                v-if="mode === 'login'"
                class="auth-recovery-actions"
            >
                <button
                    type="button"
                    class="auth-recovery-link"
                    :disabled="pending"
                    @click="finding = true; findMessage = ''"
                >
                    비밀번호 찾기
                </button>
            </div>

            <div
                v-if="message"
                class="auth-error"
                role="alert"
            >
                {{ message }}
                <button
                    v-if="status === 419"
                    type="button"
                    @click="reload"
                >
                    새로고침
                </button>
            </div>

            <button
                class="auth-submit"
                type="submit"
                :disabled="pending"
            >
                {{ pending ? '처리 중…' : mode === 'login' ? '로그인' : '회원가입' }}
            </button>
        </form>

        <p v-if="!finding" class="auth-switch">
            {{ mode === 'login' ? '아직 계정이 없으신가요?' : '이미 계정이 있으신가요?' }}
            <button
                type="button"
                :disabled="pending"
                @click="switchMode"
            >
                {{ mode === 'login' ? '회원가입' : '로그인' }}
            </button>
        </p>
    </dialog>
</template>
<style scoped>
.auth-recovery-actions {
    display: flex;
    justify-content: flex-end;
    margin: -4px 0 0;
}

.auth-recovery-link {
    border: 0;
    padding: 4px 0;
    background: transparent;
    color: #254b73;
    font-size: 13px;
    font-weight: 600;
    line-height: 1.5;
    cursor: pointer;
}

.auth-recovery-link:hover {
    text-decoration: underline;
}

.auth-recovery-link:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.auth-recovery-message {
    margin: 0;
    padding: 12px 14px;
    border: 1px solid #dbe4ee;
    border-radius: 8px;
    background: #f4f7fb;
    color: #334155;
    font-size: 13px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}
</style>