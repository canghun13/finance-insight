export type AuthUser = { id: number; name: string; email: string; is_admin?: boolean; verification_pending?: boolean };
export type AuthPayload = { user?: AuthUser; csrf_token?: string; verification_mail_sent?: boolean | null };
export type FieldErrors = Record<string, string[]>;

export class AuthError extends Error {
    constructor(public status: number, message: string, public errors: FieldErrors = {}) { super(message); }
}

export type AuthEndpoint = 'me' | 'session' | 'login' | 'register' | 'logout' | 'account' | 'account/password' | 'account/delete' | 'email/verification-notification';
export function authUrl(base: string, endpoint: AuthEndpoint): URL {
    if (endpoint === 'account/delete') endpoint = 'account';
    return new URL(`api/${endpoint}`, base);
}

export function errorMessage(status: number): string {
    if (status === 401) return '로그인 세션이 만료되었습니다. 다시 로그인해 주세요.';
    if (status === 419) return '보안 세션이 만료되었습니다. 페이지를 새로고침한 후 다시 시도해 주세요.';
    if (status === 422) return '입력 내용을 확인해 주세요.';
    if (status === 429) return '요청이 너무 많습니다. 잠시 후 다시 시도해 주세요.';
    return '요청을 처리하지 못했습니다. 잠시 후 다시 시도해 주세요.';
}

export function createAuthClient(base: string, readToken: () => string, writeToken: (token: string) => void, request: typeof fetch = fetch) {
    return async (endpoint: AuthEndpoint, body?: Record<string, string>, acceptToken: () => boolean = () => true): Promise<AuthPayload> => {
        const headers: Record<string, string> = { Accept: 'application/json' };
        if (endpoint !== 'me' && endpoint !== 'session') {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-TOKEN'] = readToken();
        }
        let response: Response;
        try {
            const method = endpoint === 'me' || endpoint === 'session' ? 'GET' : endpoint === 'account' ? 'PATCH' : endpoint === 'account/password' ? 'PUT' : endpoint === 'account/delete' ? 'DELETE' : 'POST';
            response = await request(authUrl(base, endpoint), { method, headers, credentials: 'same-origin', cache: 'no-store', ...(body ? { body: JSON.stringify(body) } : {}) });
        } catch {
            throw new AuthError(0, '네트워크 연결을 확인한 후 다시 시도해 주세요.');
        }
        const data = await response.json().catch(() => ({}));
        if (acceptToken() && typeof data.csrf_token === 'string' && data.csrf_token) writeToken(data.csrf_token);
        if (!response.ok) throw new AuthError(response.status, errorMessage(response.status), data.errors ?? {});
        return data as AuthPayload;
    };
}
