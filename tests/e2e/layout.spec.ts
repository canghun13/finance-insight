import { test, expect } from './fixtures';

test('주요 화면은 좁은 화면에서도 페이지 가로 넘침 없이 표시된다', async ({ page, isMobile }, testInfo) => {
    for (const [view, heading] of [
        ['', '대시보드'], ['companies', '기업 검색'], ['screener', '재무 스크리너'],
        ['compare', '기업 비교'], ['disclosures', '공시정보'], ['watchlist', '관심기업'],
        ['account', '계정 관리'], ['admin', '관리자 센터'],
    ]) {
        await page.goto(view ? `./?view=${view}` : './');
        await expect(page.getByRole('heading', { name: heading, exact: true }).first()).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
        if (['', 'companies', 'screener'].includes(view)) {
            await expect(isMobile ? page.getByLabel('계정 메뉴') : page.getByRole('button', { name: '로그인', exact: true }).first()).toBeVisible();
            if (view === 'screener') {
                const description = page.locator('#screener-table-description');
                await expect(description).toContainText('연간 사업보고서 기준', { timeout: 20000 });
                const before = (await description.boundingBox())!;
                expect(before.x + before.width).toBeLessThanOrEqual(page.viewportSize()!.width);
                const table = page.getByLabel('스크리너 결과 가로 스크롤');
                expect(await table.evaluate(element => { element.scrollLeft = element.scrollWidth; return element.scrollLeft; })).toBeGreaterThan(0);
                expect((await description.boundingBox())!.x).toBe(before.x);
                await table.evaluate(element => { element.scrollLeft = 0; });
            }
            await page.screenshot({ path: testInfo.outputPath(`${view || 'dashboard'}.png`), fullPage: true });
        }
    }
});

test('태블릿 너비에서도 주요 화면이 가로로 넘치지 않는다', async ({ page, isMobile }) => {
    test.skip(isMobile, '데스크톱 브라우저에서 태블릿 너비 검증');
    await page.setViewportSize({ width: 820, height: 1100 });
    for (const view of ['', 'companies', 'screener', 'compare', 'disclosures']) {
        await page.goto(view ? `./?view=${view}` : './');
        await expect(page.locator('h1').first()).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
    }
});

test('모바일 메뉴는 열림 상태를 알리고 Escape로 닫은 뒤 포커스를 되돌린다', async ({ page, isMobile }, testInfo) => {
    test.skip(!isMobile, '모바일 메뉴 검증');
    await page.setViewportSize({ width: 320, height: 360 });
    await page.goto('./');
    const menu = page.getByRole('button', { name: '메뉴 열기' });
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await menu.click();
    await expect(menu).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByRole('navigation', { name: '주 메뉴' })).toBeVisible();
    const sidebar = page.locator('.sidebar');
    await expect.poll(async () => Math.abs((await sidebar.boundingBox())?.x ?? -999)).toBeLessThan(1);
    const box = (await sidebar.boundingBox())!;
    expect(box.width).toBeLessThanOrEqual(page.viewportSize()!.width);
    expect(await sidebar.evaluate(el => Number(getComputedStyle(el).zIndex))).toBeGreaterThan(
        await page.locator('.sidebar-backdrop').evaluate(el => Number(getComputedStyle(el).zIndex)),
    );
    await page.screenshot({ path: testInfo.outputPath('menu-open-top.png') });
    const lastLink = page.getByRole('link', { name: '공시정보', exact: true });
    await lastLink.scrollIntoViewIfNeeded();
    await expect(lastLink).toBeInViewport();
    await page.screenshot({ path: testInfo.outputPath('menu-open.png') });
    await page.locator('.sidebar-backdrop').click({ position: { x: page.viewportSize()!.width - 5, y: 10 } });
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await menu.click();
    await page.keyboard.press('Escape');
    await expect(menu).toHaveAttribute('aria-expanded', 'false');
    await expect(menu).toBeFocused();
});

test('로그인과 회원가입 창은 화면에 맞고 키보드로 닫을 수 있다', async ({ page, isMobile }, testInfo) => {
    await page.goto('./');
    for (const name of ['로그인', '회원가입']) {
        if (isMobile) await page.getByLabel('계정 메뉴').click();
        const trigger = page.getByRole('button', { name, exact: true }).first();
        await trigger.click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog.getByLabel('이메일')).toBeVisible();
        const box = await dialog.boundingBox();
        expect(box).not.toBeNull();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width).toBeLessThanOrEqual(page.viewportSize()!.width);
        await dialog.screenshot({ path: testInfo.outputPath(`${name}.png`) });
        const close = dialog.getByRole('button', { name: '닫기' });
        const closeBox = (await close.boundingBox())!;
        expect(closeBox.width).toBeGreaterThanOrEqual(44);
        expect(closeBox.height).toBeGreaterThanOrEqual(44);
        if (name === '로그인') await close.click(); else await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        if (!isMobile) await expect(trigger).toBeFocused();
    }
});

test('비로그인 인증 상태와 하위 경로 파비콘을 확인한다', async ({ page, isMobile }) => {
    const requests: string[] = [];
    const statuses: number[] = [];
    page.on('request', request => {
        const path = new URL(request.url()).pathname;
        if (path.endsWith('/api/me') || path.endsWith('/api/session')) requests.push(path);
    });
    page.on('response', response => { if (new URL(response.url()).pathname.endsWith('/api/session')) statuses.push(response.status()); });
    await page.goto('./');
    await expect(isMobile ? page.getByLabel('계정 메뉴') : page.getByRole('button', { name: '로그인', exact: true })).toBeVisible();
    expect(requests.filter(path => path.endsWith('/api/me'))).toHaveLength(0);
    expect(requests.filter(path => path.endsWith('/api/session'))).toHaveLength(1);
    expect(statuses).toEqual([200]);
    if (isMobile) await page.getByRole('button', { name: '메뉴 열기' }).click();
    await page.getByRole('navigation', { name: '주 메뉴' }).getByRole('link', { name: '기업 검색', exact: true }).click();
    await expect(page.getByRole('heading', { name: '기업 검색', exact: true })).toBeVisible();
    expect(requests.filter(path => path.endsWith('/api/session'))).toHaveLength(1);
    const icon = await page.locator('link[rel="icon"]').getAttribute('href');
    const url = new URL(icon!, page.url());
    expect(url.pathname).toBe('/finance-insight-dev/favicon.svg');
    const response = await page.request.get(url.href, { maxRedirects: 0 });
    expect(response.status()).toBe(200);
    expect(response.headers()['content-type']).toContain('image/svg+xml');
});
