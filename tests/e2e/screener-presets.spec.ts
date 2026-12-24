import { test, expect } from './fixtures';

test('연간과 분기 재무 필터를 문자열로 저장하고 복원한다', async ({ page }) => {
	let presets: { id: number; name: string; version: number; conditions: Record<string, string> }[] = [];
	await page.route('**/api/**', async route => {
		const url = new URL(route.request().url()), path = url.pathname, method = route.request().method();
		if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '테스트', email: 'test@example.test' } } });
		if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { companies: [] } });
		if (path.endsWith('/api/screener-presets') && method === 'GET') return route.fulfill({ json: { presets } });
		if (path.endsWith('/api/screener-presets') && method === 'POST') { presets.push({ id: presets.length + 1, version: 1, ...route.request().postDataJSON() }); return route.fulfill({ status: 201, json: {} }); }
		if (path.endsWith('/api/financial-screener') || path.endsWith('/api/quarterly-screener')) return route.fulfill({ json: { data: [], pagination: { page: 1, last_page: 1, total: 0 }, coverage: { count: 0, active_companies: 0, incomplete: 0, oldest: null, newest: null, latest_run: null } } });
		return route.abort();
	});
	await page.goto('./?view=screener');
	await page.getByText('재무 조건 설정').click();
	const fields = [['revenue', '매출액', '원'], ['operating', '영업이익', '원'], ['profit', '당기순이익', '원'], ['roe', 'ROE', '%'], ['roa', 'ROA', '%'], ['net_margin', '순이익률', '%'], ['debt_ratio', '부채비율', '%'], ['current_ratio', '유동비율', '%'], ['revenue_growth', '매출액 증가율', '%'], ['operating_growth', '영업이익 증가율', '%'], ['profit_growth', '당기순이익 증가율', '%']] as const;
	for (const [, label, unit] of fields) {
		const group = page.getByRole('group', { name: label + ' (' + unit + ')' });
		await group.getByLabel('최소').fill(unit === '원' ? '-1' : '-5.25');
		await group.getByLabel('최대').fill(unit === '원' ? '99999999999999999' : '0');
	}
	await page.getByRole('button', { name: '조회', exact: true }).click();
	await page.getByRole('button', { name: '조건 저장', exact: true }).click();
	await page.getByLabel('조건 이름', { exact: true }).fill('연간 필터');
	await page.getByRole('button', { name: '저장', exact: true }).click();
	await expect.poll(() => presets.length).toBe(1);
	for (const [field, , unit] of fields) {
		expect(presets[0]!.conditions[field + '_min']).toBe(unit === '원' ? '-1' : '-5.25');
		expect(presets[0]!.conditions[field + '_max']).toBe(unit === '원' ? '99999999999999999' : '0');
	}
	await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('quarter');
	await page.getByRole('group', { name: '영업이익률 (%)' }).getByLabel('최소').fill('0.25');
	await page.getByRole('button', { name: '조회', exact: true }).click();
	await page.getByRole('button', { name: '조건 저장', exact: true }).click();
	await page.getByLabel('조건 이름', { exact: true }).fill('분기 필터');
	await page.getByRole('button', { name: '저장', exact: true }).click();
	await expect.poll(() => presets.length).toBe(2);
	expect(presets[1]!.conditions.operating_margin_min).toBe('0.25');
	await page.getByLabel('저장된 조건').selectOption('1');
	await page.getByRole('button', { name: '불러오기', exact: true }).click();
	await expect(page.getByRole('group', { name: 'ROE (%)' }).getByLabel('최소')).toHaveValue('-5.25');
	await expect(page.getByRole('group', { name: '매출액 (원)' }).getByLabel('최대')).toHaveValue('99999999999999999');
});

test('저장 응답 유실 시 서버 목록으로 복구한다', async ({ page }) => {
    let presets: { id: number; name: string; version: number; conditions: Record<string, string> }[] = [];
    let posts = 0;
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url()), path = url.pathname, method = route.request().method();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '테스트', email: 'test@example.test' } } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { companies: [] } });
        if (path.endsWith('/api/screener-presets') && method === 'GET') return route.fulfill({ json: { presets } });
        if (path.endsWith('/api/screener-presets') && method === 'POST') { posts++; presets.push({ id: 1, version: 1, ...route.request().postDataJSON() }); return route.abort(); }
        if (path.endsWith('/api/financial-screener')) return route.fulfill({ json: { data: [], pagination: { page: 1, last_page: 1, total: 0 }, coverage: { count: 0, active_companies: 0, incomplete: 0, oldest: null, newest: null, latest_run: null } } });
        return route.abort();
    });
    await page.goto('./?view=screener');
    await page.getByRole('button', { name: '조건 저장', exact: true }).click();
    await page.getByLabel('조건 이름', { exact: true }).fill('응답 유실');
    await page.getByRole('button', { name: '저장', exact: true }).click();
    await expect(page.getByRole('option', { name: '응답 유실' })).toHaveCount(1);
    expect(posts).toBe(1);
    await expect(page.getByRole('alert')).toContainText('다시 확인');
});

test('적용 조건 저장과 분기 복원, 이력 및 CSV 조건을 유지한다', async ({ page }) => {
    let presets: { id: number; name: string; version: number; conditions: Record<string, string> }[] = [];
    let lastQuery = '', exportQuery = '';
    await page.route('**/api/**', async route => {
        const url = new URL(route.request().url()), path = url.pathname, method = route.request().method();
        if (path.endsWith('/api/session')) return route.fulfill({ json: { user: { id: 1, name: '테스트', email: 'test@example.test' } } });
        if (path.endsWith('/api/watchlist')) return route.fulfill({ json: { companies: [] } });
        if (path.endsWith('/api/screener-presets') && method === 'GET') return route.fulfill({ json: { presets } });
        if (path.endsWith('/api/screener-presets') && method === 'POST') { const data = route.request().postDataJSON(); presets.push({ id: 1, version: 1, ...data }); return route.fulfill({ status: 201, json: { id: 1 } }); }
        if (path.endsWith('/api/screener-presets/1') && method === 'PUT') { const data = route.request().postDataJSON(); presets[0] = { id: 1, version: 1, ...data }; return route.fulfill({ json: { updated: true } }); }
        if (path.endsWith('/api/screener-presets/1') && method === 'DELETE') { presets = []; return route.fulfill({ json: { deleted: true } }); }
        if (path.endsWith('/export')) { exportQuery = url.search; return route.fulfill({ body: 'csv', headers: { 'content-type': 'text/csv' } }); }
        if (path.endsWith('/api/financial-screener') || path.endsWith('/api/quarterly-screener')) {
            lastQuery = url.search;
            return route.fulfill({ json: { data: [{ corp_code: '00000001', corp_name: '기업', stock_code: '000001', currency: 'KRW', complete: true, status: 'available', revenue: '9007199254740993' }], pagination: { page: 1, last_page: 1, total: 1 }, coverage: { count: 1, active_companies: 1, incomplete: 0, oldest: null, newest: null, latest_run: null } } });
        }
        return route.abort();
    });
    await page.goto('./?view=screener');
    await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('quarter');
    await page.getByRole('combobox', { name: '분기', exact: true }).selectOption('3');
    await page.getByText('재무 조건 설정').click();
    await page.getByRole('group', { name: '매출액 (원)' }).getByLabel('최소').fill('9007199254740993');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    await expect.poll(() => new URLSearchParams(lastQuery).get('revenue_min')).toBe('9007199254740993');
    await page.getByRole('button', { name: '조건 저장', exact: true }).click();
    await page.getByLabel('조건 이름', { exact: true }).fill('분기 조건');
    await page.getByRole('button', { name: '저장', exact: true }).click();
    await expect(page.getByRole('option', { name: '분기 조건' })).toHaveCount(1);
    await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('annual');
    await page.getByRole('button', { name: '조회', exact: true }).click();
    await page.getByLabel('저장된 조건').selectOption('1');
    await page.getByRole('button', { name: '불러오기', exact: true }).click();
    await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('quarter');
    await expect(page).toHaveURL(/screen_revenue_min=9007199254740993/);
    await expect.poll(() => new URLSearchParams(lastQuery).get('quarter')).toBe('3');
    const download = page.waitForEvent('download');
    await page.getByRole('button', { name: '전체 결과 CSV 다운로드' }).click();
    await download;
    expect(new URLSearchParams(exportQuery).get('revenue_min')).toBe('9007199254740993');
    await page.reload();
    await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('quarter');
    await page.getByLabel('저장된 조건').selectOption('1');
    await page.getByRole('button', { name: '조건 관리', exact: true }).click();
    page.once('dialog', dialog => dialog.accept('이름 변경'));
    await page.getByRole('button', { name: '이름 변경', exact: true }).click();
    await expect(page.getByRole('option', { name: '이름 변경' })).toHaveCount(1);
    await page.getByRole('button', { name: '조건 관리', exact: true }).click();
    await page.getByRole('button', { name: '덮어쓰기', exact: true }).click();
    await expect(page.getByText('저장 조건을 덮어썼습니다.')).toBeVisible();
    await page.getByRole('button', { name: '조건 관리', exact: true }).click();
    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: '삭제', exact: true }).click();
    await expect(page.getByLabel('저장된 조건')).toHaveCount(0);
});
