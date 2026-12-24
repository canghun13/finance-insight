<script setup lang="ts">
import { ref } from 'vue';
const props = defineProps<{ token: string; email: string }>();
const password = ref('');
const confirmation = ref('');
const pending = ref(false);
const message = ref('');
const done = ref(false);
async function submit() {
    if (pending.value) return;
    pending.value = true; message.value = '';
    try {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
        const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
        const response = await fetch(new URL('api/reset-password', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ email: props.email, token: props.token, password: password.value, password_confirmation: confirmation.value }) });
        const data = await response.json().catch(() => ({}));
        done.value = response.ok;
        message.value = response.ok ? '비밀번호를 변경했습니다. 다시 로그인해 주세요.' : response.status === 429 ? '요청이 너무 많습니다. 잠시 후 다시 시도해 주세요.' : (data.errors?.password?.[0] ?? '링크 또는 입력 내용을 확인해 주세요.');
        if (done.value) { password.value = ''; confirmation.value = ''; }
    } catch { message.value = '연결을 확인하고 다시 시도해 주세요.'; }
    finally { pending.value = false; }
}
</script>
<template>
    <section class="panel account-page password-reset-page">
        <h1>비밀번호 재설정</h1>
        <p class="reset-description">
            <strong>{{ email }}</strong>
            계정의 새 비밀번호를 입력해 주세요.
        </p>

        <form v-if="!done" class="auth-form" @submit.prevent="submit">
            <label>
                새 비밀번호
                <input
                    v-model="password"
                    type="password"
                    autocomplete="new-password"
                    required
                >
            </label>

            <label>
                새 비밀번호 확인
                <input
                    v-model="confirmation"
                    type="password"
                    autocomplete="new-password"
                    required
                >
            </label>

            <p class="reset-hint">
                영문 대소문자와 숫자를 포함해
                12자 이상, 72바이트 이내로 입력해 주세요.
            </p>

            <button class="auth-submit" :disabled="pending">
                {{ pending ? '처리 중…' : '비밀번호 변경' }}
            </button>
        </form>

        <p
            v-if="message"
            class="reset-message"
            :class="{ 'is-success': done }"
            role="status"
        >
            {{ message }}
        </p>
    </section>
</template>
<style scoped>
.password-reset-page {
    width: 100%;
    max-width: 520px;
    margin: 32px auto;
    padding: 32px;
    box-sizing: border-box;
}

.password-reset-page h1 {
    margin: 0 0 12px;
    font-size: 24px;
    font-weight: 700;
    line-height: 1.4;
}

.reset-description {
    margin: 0 0 28px;
    font-size: 14px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.reset-description strong {
    display: block;
    margin-bottom: 4px;
}

.password-reset-page .auth-form {
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.password-reset-page label {
    display: flex;
    flex-direction: column;
    gap: 8px;
    font-size: 14px;
    font-weight: 600;
}

.reset-hint {
    margin: 0;
    font-size: 13px;
    line-height: 1.6;
    color: #64748b;
}

.password-reset-page .auth-submit {
    min-height: 46px;
}

.reset-message {
    margin: 20px 0 0;
    font-size: 14px;
    line-height: 1.6;
    color: #b91c1c;
}

.reset-message.is-success {
    color: #15803d;
}

@media (max-width: 640px) {
    .password-reset-page {
        margin: 16px auto;
        padding: 24px 20px;
    }

    .password-reset-page h1 {
        font-size: 22px;
    }
}
</style>