import { AuthError, errorMessage } from './auth';

export function adminUrl(base: string, path: string, params: Record<string, string> = {}): URL {
    const url = new URL(`api/admin/${path}`, base);
    for (const [key, value] of Object.entries(params)) if (value) url.searchParams.set(key, value);
    return url;
}

export async function adminRequest(base: string, path: string, token: string, params: Record<string, string> = {}, body?: object, request: typeof fetch = fetch, method = 'PATCH'): Promise<any> {
    let response: Response;
    try {
        response = await request(adminUrl(base, path, params), {
            method: body ? method : 'GET', credentials: 'same-origin', cache: 'no-store',
            headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token } : {}) },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });
    } catch { throw new AuthError(0, '네트워크 연결을 확인해 주세요.'); }
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        const validation = response.status === 422 ? Object.values(data.errors ?? {}).flat().find(value => typeof value === 'string') : undefined;
        throw new AuthError(response.status, response.status === 403 ? '관리자 권한이 없습니다.' : typeof validation === 'string' ? validation : errorMessage(response.status), data.errors ?? {});
    }
    return data;
}
