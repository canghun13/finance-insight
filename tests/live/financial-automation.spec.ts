import { test, expect } from './fixtures';
import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { homedir } from 'node:os';
import { join } from 'node:path';

test('실제 임시 관리자에서 수집 관리와 자원 상태를 조회한다', async ({ page, adminAccount }) => {
    void adminAccount;
    await page.goto('./?view=admin&admin_tab=financial-automation');
    await expect(page.getByRole('heading', { name: '수집 및 자원 현황' })).toBeVisible();
    await expect(page.getByText('자동 수집:', { exact: false })).toBeVisible();
    await expect(page.getByRole('heading', { name: '작업 목록' })).toBeVisible();
    await expect(page.getByText('PHP 프로세스 메모리')).toBeVisible();
});

test('실제 수집 작업 등록과 제어 및 이력을 검증하고 테스트 데이터만 정리한다', async ({ page, adminAccount }) => {
    test.setTimeout(150000);
    const identity = await page.evaluate(async () => {
        const base = document.querySelector<HTMLMetaElement>('meta[name="app-base-url"]')!.content;
        return (await (await fetch(new URL('api/session', base), { headers: { Accept: 'application/json' } })).json()).user;
    });
    if (identity?.email !== adminAccount.email || !Number.isSafeInteger(identity.id) || identity.id < 1 || !/^automation-[0-9a-f]{32}@example\.test$/.test(adminAccount.email)) throw new Error('임시 관리자 식별 실패');
    const marker = 'e2e_' + randomBytes(12).toString('hex');
    const boot = `<?php if (getcwd() !== '/home/canghun13/finance-insight-dev') exit(1); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); if (config('database.default') !== 'mysql' || Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== 'canghun13_finance_insight_dev' || config('financial_automation.enabled')) exit(2); $db = Illuminate\\Support\\Facades\\DB::class; if (! App\\Models\\User::where('id', ${identity.id})->where('email', '${adminAccount.email}')->where('is_admin', true)->exists()) exit(3); `;
    const ssh = (code: string) => {
        const command = 'cd -P /home/canghun13/finance-insight-dev && echo ' + Buffer.from(boot + code).toString('base64') + ' | base64 -d | php';
        const r = spawnSync('ssh', ['-i', process.env.FINANCE_INSIGHT_SSH_KEY || join(homedir(), '.ssh', 'laravel_deploy'), '-o', 'IdentitiesOnly=yes', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', 'canghun13@ssh-canghun13.alwaysdata.net', command], { encoding: 'utf8' });
        if (r.status !== 0) throw new Error('개발 서버 테스트 준비 또는 정리 실패: exit ' + r.status);
        return r.stdout.trim();
    };
    const year = Number(ssh("for ($y = 2015; $y <= 2025; $y++) { if (! $db::table('financial_automation_jobs')->where('year', $y)->where('report', '11013')->exists() && ! $db::table('financial_sync_runs')->where('year', $y)->where('report', '11013')->exists()) { echo $y; exit; } } exit(4);"));
    if (!Number.isInteger(year) || year < 2015 || year > 2025) throw new Error('안전한 테스트 기간 없음');
    const protectedHash = ssh("echo hash('sha256', json_encode($db::table('financial_automation_jobs')->where('year', 2026)->where('report', '11013')->orderBy('id')->get()));");
    let jobId = 0;
    await page.route('**/api/admin/financial-automation**', async route => {
        const req = route.request(), url = new URL(req.url());
        if (['GET', 'HEAD'].includes(req.method())) return route.fallback();
        if (url.origin !== 'https://canghun13.alwaysdata.net') return route.abort();
        const body = req.postDataJSON();
        const base = '/finance-insight-dev/api/admin/financial-automation';
        const create = req.method() === 'POST' && url.pathname === base && Number(body.year) === year && body.report === '11013' && body.krx_listed_only === true;
        const control = req.method() === 'PATCH' && jobId > 0 && url.pathname === `${base}/${jobId}` && ['pause', 'resume'].includes(body.action);
        if (!create && !control) return route.abort();
        const response = await route.fetch({ maxRedirects: 0 });
        if (response.status() >= 300 && response.status() < 400) return route.abort();
        return route.fulfill({ response });
    });
    try {
        await page.goto('./?view=admin&admin_tab=financial-automation');
        await expect(page.getByText('보호 기준 설정 확인 필요')).toBeVisible();
        await expect(page.getByText('설정 안 됨').first()).toBeVisible();
        const form = page.locator('.financial-register-form');
        await form.getByLabel('사업연도').fill(String(year));
        await form.getByLabel('보고서').selectOption('11013');
        await form.getByLabel('KRX 상장기업만').check();
        await form.getByRole('button', { name: '등록' }).click();
        await expect(page.getByText('수집 작업을 등록했습니다.')).toBeVisible();
        jobId = Number(ssh(`$id = $db::table('financial_automation_jobs as j')->join('admin_activities as a', 'a.target_id', '=', 'j.id')->where('a.actor_id', ${identity.id})->where('a.action', 'financial_register')->where('j.year', ${year})->where('j.report', '11013')->value('j.id'); if (! $id) exit(5); echo $id;`));
        if (!Number.isSafeInteger(jobId) || jobId < 1) throw new Error('테스트 작업 식별 실패');
        await form.getByRole('button', { name: '등록' }).click();
        await expect(page.getByRole('alert').filter({ hasText: '이미 등록된 작업' })).toBeVisible();
        const filters = page.locator('.financial-search-form');
        await filters.getByLabel('사업연도').fill(String(year));
        await filters.getByLabel('보고서').selectOption('11013');
        await filters.getByLabel('상태').selectOption('ready');
        await filters.getByRole('button', { name: '검색' }).click();
        const job = page.locator('.financial-job').filter({ hasText: `${year}년 1분기` });
        await job.getByRole('button', { name: '상세', exact: true }).click();
        await expect(job.getByText(`작업 #${jobId}`, { exact: false })).toBeVisible();
        await job.getByRole('button', { name: '일시정지', exact: true }).click();
        await expect(page.getByText('작업을 일시정지했습니다.')).toBeVisible();
        // Attach only marked test rows to the job registered by this actor.
        ssh(`$lock = $app->make(App\\Services\\FinancialAutomationLock::class); $h = $lock->acquire(); if (! $h) exit(6); try { $db::transaction(function () use ($db) { $job = $db::table('financial_automation_jobs')->where('id', ${jobId})->where('year', ${year})->where('report', '11013')->where('status', 'paused')->whereNull('run_id')->first(); if (! $job || ! $db::table('admin_activities')->where('actor_id', ${identity.id})->where('target_id', ${jobId})->where('action', 'financial_register')->exists()) throw new Exception('job'); $company = $db::table('companies')->value('id'); if (! $company) throw new Exception('company'); $run = $db::table('financial_sync_runs')->insertGetId(['year' => ${year}, 'report' => '11013', 'status' => 'interrupted', 'error_code' => '${marker}', 'failed' => 1, 'created_at' => now(), 'updated_at' => now()]); $db::table('financial_sync_failures')->insert(['run_id' => $run, 'company_id' => $company, 'scope' => 'CFS', 'reason' => '${marker}', 'created_at' => now(), 'updated_at' => now()]); $db::table('financial_automation_jobs')->where('id', ${jobId})->update(['run_id' => $run]); }); } finally { $lock->release($h); }`);
        await filters.getByLabel('상태').selectOption('paused');
        await filters.getByRole('button', { name: '검색' }).click();
        await job.getByRole('button', { name: '상세', exact: true }).click();
        await expect(job.getByText(marker)).toBeVisible();
        await page.reload();
        await expect(job.getByText(marker)).toBeVisible();
        await job.getByRole('button', { name: '재개', exact: true }).click();
        await expect(page.getByText('작업을 재개 대기 상태로 변경했습니다.')).toBeVisible();
        await filters.getByLabel('상태').selectOption('ready');
        await filters.getByRole('button', { name: '검색' }).click();
        await job.getByRole('button', { name: '상세', exact: true }).click();
        await page.getByRole('button', { name: '활동 기록', exact: true }).click();
        await expect(page.getByText('수집 재개').first()).toBeVisible();
        await page.goBack();
        await expect(job.getByText(marker)).toBeVisible();
        await page.goForward();
        await expect(page.getByText('수집 재개').first()).toBeVisible();
    } finally {
        // The registration audit proves ownership even if an HTTP response was lost.
        ssh(`$lock = $app->make(App\\Services\\FinancialAutomationLock::class); $h = $lock->acquire(); if (! $h) exit(7); try { $db::transaction(function () use ($db) { $ids = $db::table('admin_activities')->where('actor_id', ${identity.id})->where('action', 'financial_register')->pluck('target_id'); $jobs = $db::table('financial_automation_jobs')->whereIn('id', $ids)->where('year', ${year})->where('report', '11013')->get(); if ($jobs->count() > 1) throw new Exception('ambiguous'); foreach ($jobs as $job) { if ($job->run_id !== null) { $run = $db::table('financial_sync_runs')->where('id', $job->run_id)->where('year', ${year})->where('report', '11013')->where('error_code', '${marker}')->first(); if (! $run || $db::table('financial_sync_failures')->where('run_id', $run->id)->where('reason', '!=', '${marker}')->exists()) throw new Exception('unowned run'); $db::table('financial_sync_failures')->where('run_id', $run->id)->where('reason', '${marker}')->delete(); $db::table('financial_automation_jobs')->where('id', $job->id)->update(['run_id' => null]); $db::table('financial_sync_runs')->where('id', $run->id)->where('error_code', '${marker}')->delete(); } $db::table('admin_activities')->where('actor_id', ${identity.id})->where('target_id', $job->id)->whereIn('action', ['financial_register', 'financial_pause', 'financial_resume'])->delete(); $db::table('financial_automation_jobs')->where('id', $job->id)->where('year', ${year})->where('report', '11013')->delete(); } }); } finally { $lock->release($h); }`);
        ssh(`if ($db::table('financial_sync_runs')->where('error_code', '${marker}')->exists() || $db::table('financial_sync_failures')->where('reason', '${marker}')->exists() || (${jobId} > 0 && ($db::table('financial_automation_jobs')->where('id', ${jobId})->exists() || $db::table('admin_activities')->where('actor_id', ${identity.id})->where('target_id', ${jobId})->whereIn('action', ['financial_register', 'financial_pause', 'financial_resume'])->exists()))) exit(8);`);
        expect(ssh("echo hash('sha256', json_encode($db::table('financial_automation_jobs')->where('year', 2026)->where('report', '11013')->orderBy('id')->get()));"), '기존 2026년 1분기 작업 보존').toBe(protectedHash);
    }
});
