import { test, expect } from './fixtures';

test('관리자 탭과 검색 및 상세가 새로고침과 이력에서 복원된다', async ({ page }) => {
    const member = { id: 2, name: '테스트 회원', email: 'private@example.test', is_admin: false, is_suspended: false, created_at: '2026-01-01', watchlist_count: 0 };
    const searches: string[] = [];
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url());
        if (route.request().method() !== 'GET') return route.abort();
        if (url.pathname.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (url.pathname.endsWith('/api/admin/dashboard')) return route.fulfill({ json: { total: 1, active: 1, suspended: 0, recent: [] } });
        if (url.pathname.endsWith('/api/admin/users')) { searches.push(url.searchParams.get('search') ?? ''); return route.fulfill({ json: { data: [member], total: 1, current_page: 1, last_page: 1 } }); }
        if (url.pathname.endsWith('/api/admin/users/2')) return route.fulfill({ json: { user: member } });
        if (url.pathname.endsWith('/api/admin/activities')) return route.fulfill({ json: { data: [], current_page: 1, last_page: 1 } });
        if (url.pathname.endsWith('/api/watchlist')) return route.fulfill({ json: { companies: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin');
    await page.getByRole('button', { name: '회원 관리', exact: true }).click();
    await page.getByLabel('이름 또는 이메일').fill('private@example.test');
    await page.locator('.admin-filters').getByRole('button', { name: '검색', exact: true }).click();
    await expect.poll(() => searches.at(-1)).toBe('private@example.test');
    expect(page.url()).not.toContain('private');
    await page.getByRole('button', { name: '상세', exact: true }).click();
    await expect(page.getByText('회원 상세 #2')).toBeVisible();
    await page.reload();
    await expect(page.getByLabel('이름 또는 이메일')).toHaveValue('private@example.test');
    await expect(page.getByText('회원 상세 #2')).toBeVisible();
    await page.getByRole('button', { name: '활동 기록', exact: true }).click();
    await expect(page).toHaveURL(/admin_tab=activities/);
    await page.goBack();
    await expect(page.getByText('회원 상세 #2')).toBeVisible();
    await page.goForward();
    await expect(page.getByText('관리 활동 기록이 없습니다.')).toBeVisible();
    await page.goto('./?view=admin&admin_tab=users');
    await expect(page.getByLabel('이름 또는 이메일')).toHaveValue('');
});

test('인증 갱신 시 회원 상세를 유지하고 관리자 권한이 사라지면 숨긴다', async ({ page }) => {
    const admin = { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true };
    const member = { id: 2, name: '테스트 회원', email: 'member@example.test', is_admin: false, is_suspended: false, created_at: '2026-01-01', watchlist_count: 0 };
    let user: typeof admin | null = admin;
    let listRequests = 0;
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (route.request().method() !== 'GET') return route.abort();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user } });
        if (path.endsWith('/api/admin/dashboard')) return route.fulfill({ json: { total: 1, active: 1, suspended: 0, recent: [] } });
        if (path.endsWith('/api/admin/users')) { listRequests++; return route.fulfill({ json: { data: [member], total: 1, last_page: 1, current_page: 1 } }); }
        if (path.endsWith('/api/admin/users/2')) return route.fulfill({ json: { user: member } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin');
    await page.getByRole('button', { name: '회원 관리', exact: true }).click();
    await page.getByRole('button', { name: '상세', exact: true }).click();
    const detail = page.getByText('회원 상세 #2');
    await expect(detail).toBeVisible();
    const refreshed = page.waitForResponse(response => response.url().includes('/api/session'));
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await refreshed;
    await expect(detail).toBeVisible();
    expect(listRequests).toBe(1);
    user = { ...admin, is_admin: false };
    const revoked = page.waitForResponse(response => response.url().includes('/api/session'));
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await revoked;
    await expect(page.getByText('관리자만 접근할 수 있습니다.')).toBeVisible();
    await expect(detail).toHaveCount(0);
});

test('회원 상세를 선택한 행 아래에서 펼치고 접으며 오래된 응답을 무시한다', async ({ page }) => {
    const members = [2, 3].map(id => ({ id, name: '회원 ' + id, email: id + '@example.test', is_admin: false, is_suspended: false, created_at: '2026-01-01', watchlist_count: 0 }));
    let releaseFirst!: () => void;
    const firstResponse = new Promise<void>(resolve => { releaseFirst = resolve; });
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (route.request().method() !== 'GET') return route.abort();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (path.endsWith('/api/admin/dashboard')) return route.fulfill({ json: { total: 2, active: 2, suspended: 0, recent: [] } });
        if (path.endsWith('/api/admin/users')) return route.fulfill({ json: { data: members, total: 2, current_page: 1, last_page: 1 } });
        if (path.endsWith('/api/admin/users/2')) { await firstResponse; return route.fulfill({ json: { user: members[0] } }).catch(() => {}); }
        if (path.endsWith('/api/admin/users/3')) return route.fulfill({ json: { user: members[1] } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    try {
        await page.goto('./?view=admin');
        await page.getByRole('button', { name: '회원 관리', exact: true }).click();
        await expect(page.getByText('검색 결과 2명')).toBeVisible();
        const groups = page.locator('.admin-member-group');
        await groups.nth(0).getByRole('button', { name: '상세', exact: true }).click();
        await expect(groups.nth(0).getByRole('status')).toBeVisible();
        await expect(page.getByLabel('이름 또는 이메일')).toBeVisible();
        await expect(groups.nth(1)).toBeVisible();
        await groups.nth(1).getByRole('button', { name: '상세', exact: true }).click();
        await expect(groups.nth(1).getByText('회원 상세 #3')).toBeVisible();
        const staleResponse = page.waitForResponse(response => response.url().endsWith('/api/admin/users/2'));
        releaseFirst();
        await staleResponse;
        await expect(groups.nth(0).getByText('회원 상세 #2')).toHaveCount(0);
        await groups.nth(1).getByRole('button', { name: '상세 접기' }).click();
        await expect(page.getByText('회원 상세 #3')).toHaveCount(0);
        await groups.nth(1).getByRole('button', { name: '상세', exact: true }).click();
        await expect(groups.nth(1).getByText('회원 상세 #3')).toBeVisible();
        await page.getByRole('button', { name: '초기화' }).click();
        await expect(page.getByText('회원 상세 #3')).toHaveCount(0);
    } finally { releaseFirst(); }
});

test('검색과 페이지 이동, 빈 결과, 활동 기록 및 상태 변경 안내를 표시한다', async ({ page }) => {
    const member = { id: 2, name: '일반 회원', email: 'member@example.test', is_admin: false, is_suspended: false, created_at: '2026-01-02T00:00:00.000000Z', watchlist_count: 3 };
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url());
        if (route.request().method() !== 'GET') return route.abort();
        if (url.pathname.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'admin@example.test', is_admin: true } } });
        if (url.pathname.endsWith('/api/admin/dashboard')) return route.fulfill({ json: { total: 1, active: 1, suspended: 0, recent: [member] } });
        if (url.pathname.endsWith('/api/admin/users')) {
            const empty = url.searchParams.has('search') || url.searchParams.get('page') === '2';
            return route.fulfill({ json: { data: empty ? [] : [member], total: empty ? 0 : 21, current_page: Number(url.searchParams.get('page') || 1), last_page: empty ? 1 : 2 } });
        }
        if (url.pathname.endsWith('/api/admin/activities')) return route.fulfill({ json: { data: [{ id: 1, actor_id: null, target_id: 2, action: 'suspend', reason: '테스트 사유', created_at: '2026-01-02 12:34:56' }], current_page: 1, last_page: 1 } });
        if (url.pathname.endsWith('/api/watchlist')) return route.fulfill({ json: { data: [] } });
        return route.abort();
    });
    await page.goto('./?view=admin');
    await expect(page.getByText('2026-01-02', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: '회원 관리', exact: true }).click();
    await expect(page.getByText('검색 결과 21명')).toBeVisible();
    await page.getByRole('button', { name: '계정 정지', exact: true }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByText('member@example.test', { exact: false })).toBeVisible();
    await expect(dialog.getByRole('button', { name: '계정 정지 확인' })).toBeDisabled();
    await dialog.getByRole('button', { name: '취소' }).click();
    await page.getByRole('button', { name: '다음', exact: true }).click();
    await expect(page.getByText('검색 결과가 없습니다.')).toBeVisible();
    await page.getByLabel('이름 또는 이메일').fill('없는 회원');
    await page.locator('.admin-filters').getByRole('button', { name: '검색', exact: true }).click();
    await expect(page.getByText('검색 결과 0명')).toBeVisible();
    await page.getByRole('button', { name: '초기화' }).click();
    await expect(page.getByText('검색 결과 21명')).toBeVisible();
    await page.getByRole('button', { name: '활동 기록', exact: true }).click();
    await expect(page.getByText('기록 없음')).toBeVisible();
    await expect(page.getByText('2026-01-02 12:34:56')).toBeVisible();
    await expect(page.getByText('테스트 사유')).toBeVisible();
});
