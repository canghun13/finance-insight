import { test, expect } from './fixtures';

test('그룹 URL 복원과 이력 및 삭제 후 선택 상태', async ({ page }) => {
    let groups = [{ id: 1, name: '성장' }, { id: 2, name: '가치' }];
    const companies = [{ corp_code: '00000001', corp_name: '기업1', stock_code: '1', is_active: true, group_id: 1 }, { corp_code: '00000002', corp_name: '기업2', stock_code: '2', is_active: true, group_id: null as number | null }];
    let disclosureGroup = '';
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url()), path = url.pathname, method = route.request().method();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '관리자', email: 'a@example.test' } } });
        if (path.endsWith('/api/watchlist-groups') && method === 'GET') return route.fulfill({ json: { groups } });
        if (path.endsWith('/api/watchlist-groups/1') && method === 'DELETE') { groups = groups.filter(g => g.id !== 1); companies[0]!.group_id = null; return route.fulfill({ json: { deleted: true } }); }
        if (path.endsWith('/api/watchlist') && method === 'GET') return route.fulfill({ json: { companies } });
        if (path.endsWith('/api/watchlist-disclosures')) { disclosureGroup = url.searchParams.get('group') ?? ''; return route.fulfill({ json: { data: [], pagination: { total: 0, last_page: 1 }, meta: { watchlist_empty: false } } }); }
        return route.abort();
    });
    await page.goto('./?view=watchlist&watch_group=1');
    await expect(page.getByRole('button', { name: '성장 1' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByLabel('기업1 선택')).toBeVisible();
    await expect(page.getByLabel('기업2 선택')).toHaveCount(0);
    await expect.poll(() => disclosureGroup).toBe('1');
    await page.reload();
    await expect(page.getByRole('button', { name: '성장 1' })).toHaveAttribute('aria-pressed', 'true');
    await page.getByLabel('기업1 선택').check();
    await page.getByRole('button', { name: '미분류 1' }).click();
    await expect(page.getByText('0개 선택')).toBeVisible();
    await expect(page).toHaveURL(/watch_group=ungrouped/);
    await expect.poll(() => disclosureGroup).toBe('ungrouped');
    await page.goBack();
    await expect(page.getByRole('button', { name: '성장 1' })).toHaveAttribute('aria-pressed', 'true');
    await page.goForward();
    await expect(page.getByRole('button', { name: '미분류 1' })).toHaveAttribute('aria-pressed', 'true');
    await page.getByRole('button', { name: '성장 1' }).click();
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: '삭제', exact: true }).click();
    await expect(page.getByRole('button', { name: '전체 2' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page).not.toHaveURL(/watch_group=/);
    await expect(page.getByRole('button', { name: '미분류 2' })).toBeVisible();
    await page.goto('./?view=watchlist&watch_group=999');
    await expect(page.getByRole('button', { name: '전체 2' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page).not.toHaveURL(/watch_group=/);
});

test('일괄 선택과 이동 삭제, 상세 및 비교 연결', async ({ page }) => {
    let companies = [1, 2, 3, 4].map(id => ({ corp_code: String(id).padStart(8, '0'), corp_name: '기업' + id, stock_code: String(id), is_active: true, group_id: null as number | null }));
    let writes = 0;
    await page.route('**/api/**', async route => {
        const path = new URL(route.request().url()).pathname;
        const method = route.request().method();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '테스트', email: 'a@example.test' } } });
        if (path.endsWith('/api/watchlist-groups')) return route.fulfill({ json: { groups: [{ id: 1, name: '그룹' }] } });
        if (path.endsWith('/api/watchlist-disclosures')) return route.fulfill({ json: { data: [], pagination: { total: 0, last_page: 1 }, meta: { watchlist_empty: false } } });
        if (path.endsWith('/api/watchlist') && method === 'GET') return route.fulfill({ json: { companies } });
        if (path.endsWith('/api/watchlist/bulk') && method === 'POST') {
            writes++; const body = route.request().postDataJSON();
            if (body.action === 'move') companies.forEach(c => { if (body.companies.includes(c.corp_code)) c.group_id = body.group_id; });
            else companies = companies.filter(c => !body.companies.includes(c.corp_code));
            return route.fulfill({ json: { updated: body.companies.length } });
        }
        if (path.includes('/api/watchlist/') && method === 'PATCH') return route.fulfill({ json: { moved: true } });
        if (path.includes('/api/watchlist/') && method === 'DELETE') return route.fulfill({ status: 500, json: {} });
        return route.abort();
    });
    await page.goto('./?view=watchlist');
    await page.getByLabel('기업1 선택').check();
    await page.getByLabel('기업1 선택').uncheck();
    expect(writes).toBe(0);
    await page.getByLabel('기업1 선택').check();
    await page.getByLabel('기업2 선택').check();
    await page.getByLabel('일괄 이동할 그룹').selectOption('1');
    await page.getByRole('button', { name: '이동', exact: true }).click();
    await expect(page.getByRole('button', { name: '그룹 2' })).toBeVisible();
    await page.getByRole('button', { name: '그룹 2' }).click();
    await page.getByLabel('현재 목록 전체 선택').check();
    page.once('dialog', async dialog => { expect(dialog.message()).toContain('2개'); await dialog.dismiss(); });
    await page.getByRole('button', { name: '선택 삭제' }).click();
    expect(writes).toBe(1);
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: '선택 삭제' }).click();
    await expect(page.getByRole('button', { name: '그룹 0' })).toBeVisible();
    await page.getByRole('button', { name: '전체 2' }).click();
    const wrap = page.locator('.watchlist-company-wrap').first();
    await wrap.click({ position: { x: (await wrap.boundingBox())!.width - 2, y: 5 } });
    await expect(page).toHaveURL(/view=watchlist/);
    await page.getByLabel('기업3 관심기업 해제').click();
    await expect(page).toHaveURL(/view=watchlist/);
    await page.getByRole('button', { name: /기업3/ }).first().click();
    await expect(page).toHaveURL(/company=00000003/);
    await page.goBack();
    await expect(page.getByLabel('기업3 선택')).toBeVisible();
    await page.getByLabel('기업3 선택').check();
    await expect(page.getByRole('button', { name: '기업 비교' })).toBeDisabled();
    await page.getByLabel('기업4 선택').check();
    await expect(page).toHaveURL(/view=watchlist/);
    await page.getByLabel('기업3 그룹').selectOption('1');
    await expect(page).toHaveURL(/view=watchlist/);
    await expect(page.getByText('0개 선택')).toBeVisible();
    await page.getByLabel('기업3 선택').check();
    await page.getByLabel('기업4 선택').check();
    await page.getByRole('button', { name: '기업 비교' }).click();
    await expect(page).toHaveURL(/compare_codes=00000003%2C00000004/);
});

test('관심기업 그룹을 만들고 기업을 이동하며 삭제 시 미분류로 돌린다', async ({ page }) => {
    let groups: { id: number; name: string }[] = [];
    const companies: { corp_code: string; corp_name: string; stock_code: string; is_active: boolean; group_id: number | null }[] = [
        { corp_code: '00000001', corp_name: '테스트 기업', stock_code: '000001', is_active: true, group_id: null },
        { corp_code: '00000002', corp_name: '다른 기업', stock_code: '000002', is_active: true, group_id: null },
    ];
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url());
        const path = url.pathname;
        const method = route.request().method();
        if (path.endsWith('/api/session') && method === 'GET') return route.fulfill({ json: { user: { id: 1, name: '테스트', email: 'user@example.test' } } });
        if (path.endsWith('/api/watchlist-disclosures') && method === 'GET') return route.fulfill({ json: { data: [], pagination: { total: 0, last_page: 1 }, meta: { watchlist_empty: false } } });
        if (path.endsWith('/api/watchlist') && method === 'GET') return route.fulfill({ json: { companies } });
        if (path.endsWith('/api/watchlist-groups') && method === 'GET') return route.fulfill({ json: { groups } });
        if (path.endsWith('/api/watchlist-groups') && method === 'POST') {
            if (groups.length) return route.fulfill({ status: 422, json: { errors: { name: ['이미 사용 중인 그룹 이름입니다.'] } } });
            const group = { id: 1, name: route.request().postDataJSON().name };
            groups.push(group); return route.fulfill({ status: 201, json: { group } });
        }
        if (path.endsWith('/api/watchlist-groups/1') && method === 'PATCH') {
            groups[0].name = route.request().postDataJSON().name; return route.fulfill({ json: { group: groups[0] } });
        }
        if (path.endsWith('/api/watchlist-groups/1') && method === 'DELETE') {
            groups = []; companies.forEach(c => { c.group_id = null; }); return route.fulfill({ json: { deleted: true } });
        }
        if (path.endsWith('/api/watchlist/00000001/group') && method === 'PATCH') {
            companies[0].group_id = route.request().postDataJSON().group_id; return route.fulfill({ json: { moved: true } });
        }
        return route.abort();
    });
    await page.goto('./?view=watchlist');
    const tabs = page.getByRole('navigation', { name: '관심기업 그룹' });
    await expect(tabs.getByRole('button', { name: '미분류 2' })).toBeVisible();
    await page.getByRole('button', { name: '+ 그룹 만들기' }).click();
    await page.getByLabel('새 그룹 이름').fill('성장주');
    await page.getByRole('button', { name: '저장', exact: true }).click();
    await expect(tabs.getByRole('button', { name: '성장주 0' })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.getByText('이 그룹에 관심기업이 없습니다')).toBeVisible();
    await page.getByRole('button', { name: '+ 그룹 만들기' }).click();
    await page.getByLabel('새 그룹 이름').fill('성장주');
    await page.getByRole('button', { name: '저장', exact: true }).click();
    await expect(page.getByRole('alert')).toContainText('이미 사용 중인 그룹 이름입니다.');
    await page.getByRole('button', { name: '취소', exact: true }).click();
    await tabs.getByRole('button', { name: '미분류 2' }).click();
    await expect(page.getByLabel('테스트 기업 그룹')).toBeEnabled();
    await page.getByLabel('테스트 기업 그룹').selectOption('1');
    await expect(tabs.getByRole('button', { name: '미분류 1' })).toBeVisible();
    await tabs.getByRole('button', { name: '성장주 1' }).click();
    await expect(page.getByRole('button', { name: /테스트 기업/ }).first()).toBeVisible();
    await expect(page.getByRole('button', { name: /다른 기업/ })).toHaveCount(0);
    await page.getByRole('button', { name: '이름 변경' }).click();
    await page.getByLabel('그룹 이름 변경').fill('가치주');
    await page.getByRole('button', { name: '저장', exact: true }).click();
    await expect(tabs.getByRole('button', { name: '가치주 1' })).toBeVisible();
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: '삭제', exact: true }).click();
    await expect(tabs.getByRole('button', { name: '미분류 2' })).toBeVisible();
    await expect(page.getByRole('heading', { name: '관심기업 최근 공시' })).toBeVisible();
    await page.setViewportSize({ width: 768, height: 1024 });
    await expect(tabs.getByRole('button', { name: '미분류 2' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});

test('실제 개발 사이트의 비로그인 태블릿 관심기업 화면을 확인한다', async ({ page }) => {
    await page.setViewportSize({ width: 768, height: 1024 });
    await page.goto('./?view=watchlist');
    await expect(page.getByRole('heading', { name: '관심기업', exact: true })).toBeVisible();
    await expect(page.getByText('로그인이 필요합니다')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
});
