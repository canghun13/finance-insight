import { test, expect } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { readFile } from 'node:fs/promises';

test.use({ trace: 'off', screenshot: 'off' });
test('개발 전용 임시 계정으로 저장 조건을 검증하고 정리한다', async ({ page }, info) => {
	test.skip(process.env.FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT !== '1', '임시 계정 생성은 명시적으로 실행할 때만 허용됩니다.');
	test.setTimeout(90000);
	const origin = 'https://canghun13.alwaysdata.net', prefix = '/finance-insight-dev/';
	const email = 'preset-test-' + randomBytes(12).toString('hex') + '@example.test';
	const password = 'Ab9' + randomBytes(20).toString('hex');
	let registered = false;
	await page.route('**/*', async route => {
		const url = new URL(route.request().url()), method = route.request().method();
		if (url.origin !== origin || !url.pathname.startsWith(prefix)) return route.abort();
		if (!['GET', 'HEAD'].includes(method) && !((url.pathname === prefix + 'api/register' && method === 'POST') || (url.pathname === prefix + 'api/account' && method === 'DELETE') || (url.pathname.startsWith(prefix + 'api/screener-presets') && ['POST', 'PUT', 'DELETE'].includes(method)))) return route.abort();
		return route.continue();
	});
	try {
		await page.goto(origin + prefix + '?view=screener');
		const result = await page.evaluate(async ({ email, password }) => {
			const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
			const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
			const response = await fetch(new URL('api/register', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ name: '임시 검증', email, password, password_confirmation: password }) });
			return response.status;
		}, { email, password });
		expect(result).toBe(201); registered = true;
		await page.reload();
		await page.getByRole('button', { name: '조건 저장', exact: true }).click();
		await page.getByLabel('조건 이름', { exact: true }).fill('임시 저장 조건');
		await page.getByRole('button', { name: '저장', exact: true }).click();
		await expect(page.getByRole('option', { name: '임시 저장 조건' })).toHaveCount(1);
		await page.getByLabel('저장된 조건').selectOption({ label: '임시 저장 조건' });
		await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('quarter');
		await page.getByRole('button', { name: '조회', exact: true }).click();
		await page.getByRole('button', { name: '불러오기', exact: true }).click();
		await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('annual');
		const download = page.waitForEvent('download');
		await page.getByRole('button', { name: '전체 결과 CSV 다운로드' }).click();
		await download;
		await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('quarter');
		await page.getByRole('button', { name: '조회', exact: true }).click();
		await expect(page).toHaveURL(/screen_mode=quarter/);
		await page.getByRole('button', { name: '조건 관리', exact: true }).click();
		page.once('dialog', dialog => dialog.accept('임시 수정 조건'));
		await page.getByRole('button', { name: '이름 변경', exact: true }).click();
		await expect(page.getByRole('option', { name: '임시 수정 조건' })).toHaveCount(1);
		await page.getByRole('button', { name: '조건 관리', exact: true }).click();
		await page.getByRole('button', { name: '덮어쓰기', exact: true }).click();
		await expect(page.getByText('저장 조건을 덮어썼습니다.')).toBeVisible();
		for (const [name, width] of [['desktop', 1440], ['tablet', 768], ['mobile', 390]] as const) {
			await page.setViewportSize({ width, height: 900 });
			await page.screenshot({ path: info.outputPath(name + '.png'), fullPage: true, animations: 'disabled' });
			expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
		}
		await page.reload();
		await expect(page.getByRole('option', { name: '임시 수정 조건' })).toHaveCount(1);
		await page.getByLabel('저장된 조건').selectOption({ label: '임시 수정 조건' });
		await page.getByRole('button', { name: '조건 관리', exact: true }).click();
		page.once('dialog', dialog => dialog.accept());
		await page.getByRole('button', { name: '삭제', exact: true }).click();
		await expect(page.getByLabel('저장된 조건')).toHaveCount(0);
	} finally {
		if (registered) {
			const status = await page.evaluate(async password => {
				const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
				const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
				const response = await fetch(new URL('api/account', base), { method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ current_password: password, confirmation: '탈퇴' }) });
				return response.status;
			}, password);
			expect(status, '임시 계정 정리').toBe(200);
		}
	}
});

test('실제 분기 조건과 이력 및 응답 유실을 검증한다', async ({ page }) => {
	test.skip(process.env.FINANCE_INSIGHT_LIVE_TEMP_ACCOUNT !== '1');
	test.setTimeout(90000);
	const origin = 'https://canghun13.alwaysdata.net', prefix = '/finance-insight-dev/';
	const email = 'preset-test-' + randomBytes(12).toString('hex') + '@example.test';
	const password = 'Ab9' + randomBytes(20).toString('hex');
	let registered = false, loseResponse = true, injectError = false, lossStatus = 0, lossMessage = '';
	await page.route('**/*', async route => {
		const url = new URL(route.request().url()), method = route.request().method();
		if (url.origin !== origin || !url.pathname.startsWith(prefix)) return route.abort();
		if (!['GET', 'HEAD'].includes(method) && !((url.pathname === prefix + 'api/register' && method === 'POST') || (url.pathname === prefix + 'api/account' && method === 'DELETE') || (url.pathname.startsWith(prefix + 'api/screener-presets') && ['POST', 'PUT', 'DELETE'].includes(method)))) return route.abort();
		if (url.pathname === prefix + 'api/screener-presets' && method === 'POST' && loseResponse) {
			loseResponse = false;
			const response = await route.fetch({ maxRedirects: 0 });
			lossStatus = response.status();
			if (lossStatus !== 201) { lossMessage = await response.text(); return route.fulfill({ response }); }
			return route.abort();
		}
		if (url.pathname.startsWith(prefix + 'api/screener-presets/') && method === 'PUT' && injectError) { injectError = false; return route.fulfill({ status: 503, json: {} }); }
		return route.continue();
	});
	try {
		await page.goto(origin + prefix + '?view=screener');
		const result = await page.evaluate(async ({ email, password }) => {
			const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
			const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
			return (await fetch(new URL('api/register', base), { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ name: '임시 검증', email, password, password_confirmation: password }) })).status;
		}, { email, password });
		expect(result).toBe(201); registered = true;
		await page.reload();
		await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('quarter');
		await page.getByLabel('사업연도').fill('2026');
		await page.getByRole('combobox', { name: '분기', exact: true }).selectOption('3');
		await page.getByRole('combobox', { name: '실적 기준', exact: true }).selectOption('cumulative');
		await page.getByRole('button', { name: '조회', exact: true }).click();
		await expect(page).toHaveURL(/screen_quarter=3/);
		await page.getByRole('button', { name: '조건 저장', exact: true }).click();
		await page.getByLabel('조건 이름', { exact: true }).fill('분기 응답 유실');
		await page.getByRole('button', { name: '저장', exact: true }).click();
		await expect.poll(() => lossStatus).not.toBe(0);
		expect(lossStatus, lossMessage).toBe(201);
		await expect(page.getByRole('option', { name: '분기 응답 유실' })).toHaveCount(1);
		await expect(page.getByRole('alert')).toContainText('다시 확인');
		await page.getByLabel('저장된 조건').selectOption({ label: '분기 응답 유실' });
		injectError = true;
		await page.getByRole('button', { name: '조건 관리', exact: true }).click();
		page.once('dialog', dialog => dialog.accept('저장되면 안 되는 이름'));
		await page.getByRole('button', { name: '이름 변경', exact: true }).click();
		await expect(page.getByRole('alert')).toContainText('다시 확인');
		await expect(page.getByRole('option', { name: '분기 응답 유실' })).toHaveCount(1);
		await expect(page.getByRole('option', { name: '저장되면 안 되는 이름' })).toHaveCount(0);
		await page.getByRole('combobox', { name: '기간', exact: true }).selectOption('annual');
		await page.getByRole('button', { name: '조회', exact: true }).click();
		await expect(page).toHaveURL(/screen_mode=annual/);
		await page.getByRole('button', { name: '불러오기', exact: true }).click();
		await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('quarter');
		await expect(page.getByRole('combobox', { name: '분기', exact: true })).toHaveValue('3');
		await expect(page.getByRole('combobox', { name: '실적 기준', exact: true })).toHaveValue('cumulative');
		const csvResponse = page.waitForResponse(response => response.url().includes('/api/quarterly-screener/export'));
		const download = page.waitForEvent('download');
		await page.getByRole('button', { name: '전체 결과 CSV 다운로드' }).click();
		const response = await csvResponse; const file = await download;
		expect(response.status()).toBe(200);
		const params = new URL(response.url()).searchParams;
		expect([params.get('year'), params.get('quarter'), params.get('basis')]).toEqual(['2026', '3', 'cumulative']);
		expect((await readFile(await file.path(), 'utf8'))).toContain(',2026,3,cumulative,');
		await page.goBack();
		await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('annual');
		await page.goForward();
		await expect(page.getByRole('combobox', { name: '기간', exact: true })).toHaveValue('quarter');
		await expect(page.getByRole('combobox', { name: '분기', exact: true })).toHaveValue('3');
	} finally {
		if (registered) {
			const status = await page.evaluate(async password => {
				const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
				const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content;
				return (await fetch(new URL('api/account', base), { method: 'DELETE', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token }, body: JSON.stringify({ current_password: password, confirmation: '탈퇴' }) })).status;
			}, password);
			expect(status, '임시 계정 정리').toBe(200);
		}
	}
});
