<script setup lang="ts">
import { ref } from 'vue';

defineProps<{ email: string }>();

const pending = ref(false);
const message = ref('');

async function resend() {
    if (pending.value) return;

    pending.value = true;
    message.value = '';

    try {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
        const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;

        const result = await fetch(
            new URL('api/email/verification-notification', base),
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': token
                }
            }
        );

        message.value = result.ok
            ? '인증 메일을 보냈습니다. 받은 편지함을 확인해 주세요.'
            : result.status === 429
                ? '요청이 너무 많습니다. 잠시 후 다시 시도해 주세요.'
                : '메일을 보내지 못했습니다. 잠시 후 다시 시도해 주세요.';
    } catch {
        message.value = '네트워크 연결을 확인하고 다시 시도해 주세요.';
    } finally {
        pending.value = false;
    }
}
</script>

<template>
    <section
        class="panel account-page email-verification-page"
        aria-labelledby="verification-title"
    >
        <h1 id="verification-title">이메일 인증이 필요합니다</h1>

        <p class="verification-description">
            <strong>{{ email }}</strong>
            위 이메일 주소로 발송된 인증 메일을 확인해 주세요.
        </p>

        <p class="verification-hint">
            메일을 받지 못했다면 스팸 메일함을 확인하거나
            아래 버튼을 눌러 다시 요청해 주세요.
        </p>

        <button
            class="auth-submit"
            :disabled="pending"
            @click="resend"
        >
            {{ pending ? '발송 중…' : '인증 메일 다시 보내기' }}
        </button>

        <p
            v-if="message"
            class="verification-message"
            role="status"
        >
            {{ message }}
        </p>
    </section>
</template>

<style scoped>
.email-verification-page {
    width: 100%;
    max-width: 520px;
    margin: 32px auto;
    padding: 32px;
    box-sizing: border-box;
}

.email-verification-page h1 {
    margin: 0 0 12px;
    font-size: 24px;
    font-weight: 700;
    line-height: 1.4;
}

.verification-description {
    margin: 0 0 20px;
    font-size: 14px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.verification-description strong {
    display: block;
    margin-bottom: 4px;
}

.verification-hint {
    margin: 0 0 24px;
    font-size: 13px;
    line-height: 1.7;
    color: #64748b;
}

.email-verification-page .auth-submit {
    width: 100%;
    min-height: 46px;
}

.verification-message {
    margin: 20px 0 0;
    font-size: 14px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

@media (max-width: 640px) {
    .email-verification-page {
        margin: 16px auto;
        padding: 24px 20px;
    }

    .email-verification-page h1 {
        font-size: 22px;
    }
}
</style>