import { onBeforeUnmount, onMounted, ref } from 'vue';
import { AuthError, createAuthClient, type AuthUser } from './auth';

export function useAuth() {
    const user = ref<AuthUser | null>(null);
    const checking = ref(true);
    const notice = ref('');
    const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')?.content;
    const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    if (!base || !token) throw new Error('Missing application base URL or CSRF token');
    const request = createAuthClient(base, () => token.content, value => { token.content = value; });
    let generation = 0;
    let changing = false;
    let pendingRefresh: Promise<void> | null = null;
    function refresh(): Promise<void> {
        if (changing) return Promise.resolve();
        if (pendingRefresh) return pendingRefresh;
        pendingRefresh = check().finally(() => { pendingRefresh = null; });
        return pendingRefresh;
    }
    async function check() {
        const current = ++generation;
        try { const result = await request('session', undefined, () => current === generation); if (current === generation) user.value = result.user ?? null; }
        catch (error) {
            if (current !== generation) return;
            if (error instanceof AuthError && error.status === 401) {
                if (user.value) notice.value = error.message;
                user.value = null;
            } else { notice.value = '로그인 상태를 확인하지 못했습니다. 새로고침 후 다시 확인해 주세요.'; }
        } finally { if (current === generation) checking.value = false; }
    }
    async function submit(mode: 'login' | 'register', data: Record<string, string>) {
        if (pendingRefresh) await pendingRefresh;
        if (changing) throw new AuthError(0, '다른 요청이 진행 중입니다.');
        changing = true; ++generation;
        try {
            const result = await request(mode, data);
            user.value = result.user ?? null;
            notice.value = result.verification_mail_sent === false ? '인증 메일을 보내지 못했습니다. 인증 안내 화면에서 다시 요청해 주세요.' : '';
        } finally { changing = false; checking.value = false; }
    }
    async function logout() {
        if (pendingRefresh) await pendingRefresh;
        if (changing) return;
        changing = true; ++generation;
        try { await request('logout'); user.value = null; notice.value = ''; }
        catch (error) {
            if (error instanceof AuthError && error.status === 401) user.value = null;
            notice.value = error instanceof AuthError ? error.message : '로그아웃하지 못했습니다.';
        } finally { changing = false; checking.value = false; }
    }
    async function account(endpoint: 'account' | 'account/password' | 'account/delete', data: Record<string, string>) {
        if (pendingRefresh) await pendingRefresh;
        if (changing) throw new AuthError(0, '다른 요청이 진행 중입니다.');
        changing = true; ++generation;
        try {
            const result = await request(endpoint, data);
            user.value = endpoint === 'account/delete' ? null : result.user ?? null;
            notice.value = '';
        } catch (error) {
            if (error instanceof AuthError && error.status === 401) { user.value = null; notice.value = error.message; }
            throw error;
        } finally { changing = false; checking.value = false; }
    }
    const onVisibility = () => { if (document.visibilityState === 'visible') void refresh(); };
    onMounted(() => { void refresh(); document.addEventListener('visibilitychange', onVisibility); });
    onBeforeUnmount(() => document.removeEventListener('visibilitychange', onVisibility));
    return { user, checking, notice, submit, logout, refresh, account };
}
