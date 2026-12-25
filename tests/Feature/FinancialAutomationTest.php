<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\FinancialAutomationLock;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialAutomationTest extends TestCase
{
    use RefreshDatabase;

    private $quotaFile;
    private string $mode = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        $this->quotaFile = tmpfile();
        $path = stream_get_meta_data($this->quotaFile)['uri'];
        fwrite($this->quotaFile, json_encode(['used_bytes' => 100, 'limit_bytes' => 1000000, 'measured_at' => time()]));
        fflush($this->quotaFile);
        config()->set('services.dart.key', 'fixture');
        config()->set('financial_automation.quota_report_path', $path);
        config()->set('financial_automation.min_quota_free_bytes', 1);
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
        config()->set('financial_automation.quota_report_max_age_seconds', 900);
        config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($this->mode === 'valid') {
                $names = ['매출액', '영업이익', '당기순이익', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'];
                $report = $request['reprt_code'];
                $rows = [];
                foreach ($names as $i => $name) {
                    $rows[] = ['corp_code' => '00000001', 'bsns_year' => '2025', 'reprt_code' => $report, 'fs_div' => 'CFS',
                        'sj_div' => $i < 3 ? 'IS' : 'BS', 'account_nm' => $name, 'currency' => 'KRW', 'rcept_no' => '20260301000001',
                        'thstrm_amount' => $report === '11011' ? '1000' : '200', 'thstrm_add_amount' => '700',
                        'frmtrm_amount' => '800', 'frmtrm_add_amount' => '600',
                        'thstrm_dt' => $i < 3 ? ($report === '11011' ? '2025.01.01 ~ 2025.12.31' : '2025.01.01 ~ 2025.09.30') : ($report === '11011' ? '2025.12.31 현재' : '2025.09.30 현재'),
                        'frmtrm_dt' => $i < 3 ? ($report === '11011' ? '2024.01.01 ~ 2024.12.31' : '2024.01.01 ~ 2024.09.30') : '2024.12.31 현재'];
                }
                return Http::response(['status' => '000', 'list' => $rows]);
            }
            return match ($this->mode) {
                'unavailable' => Http::response([], 503),
                'limit' => Http::response(['status' => '020']),
                'configuration' => Http::response(['status' => '010']),
                'company_limit' => Http::response(['status' => '021']),
                'bad_parameter' => Http::response(['status' => '100']),
                'invalid' => Http::response(['status' => '000', 'list' => 'bad']),
                'invalid_json' => Http::response('{invalid-json'),
                'data' => Http::response(['status' => '000', 'list' => [[
                    'corp_code' => '00000001', 'bsns_year' => '2024', 'reprt_code' => '11013',
                    'fs_div' => 'CFS', 'account_nm' => 'Revenue', 'sj_div' => 'IS', 'rcept_no' => '1', 'currency' => 'KRW',
                ]]]),
                default => Http::response(['status' => '013']),
            };
        });
    }

    protected function tearDown(): void
    {
        fclose($this->quotaFile);
        parent::tearDown();
    }

    private function register(): int
    {
        $this->artisan('dart:automation-register', ['year' => '2025', 'report' => '11013'])->assertSuccessful();
        return (int) DB::table('financial_automation_jobs')->value('id');
    }

    private function enable(): void
    {
        config()->set('financial_automation.enabled', true);
    }

    private function companies(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) Company::create(['corp_code' => sprintf('%08d', $i), 'stock_code' => sprintf('%06d', $i), 'corp_name' => 'Company', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
    }

    public function test_disabled_by_default_and_duplicate_registration_is_rejected(): void
    {
        $this->assertFalse(config('financial_automation.enabled'));
        $id = $this->register();
        $this->artisan('dart:automation-register', ['year' => '2025', 'report' => '11013'])->assertFailed();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'ready', 'run_id' => null]);
        $this->assertDatabaseCount('financial_sync_runs', 0);
        Http::assertNothingSent();
    }

    public function test_batches_resume_and_manual_running_history_is_untouched(): void
    {
        $this->companies(201);
        DB::table('financial_sync_runs')->insert(['id' => 8, 'year' => 2025, 'report' => '11011', 'status' => 'running', 'processed' => 7, 'created_at' => now(), 'updated_at' => now()]);
        $id = $this->register(); $this->enable();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $job = DB::table('financial_automation_jobs')->find($id);
        $this->assertNotEquals(8, $job->run_id);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'status' => 'paused', 'processed' => 100]);
        $this->artisan('dart:sync-financials', ['--resume' => $job->run_id])->assertFailed();
        $this->artisan('dart:automation-control', ['action' => 'pause', 'job' => $id])->assertSuccessful();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'processed' => 100]);
        $this->artisan('dart:automation-control', ['action' => 'resume', 'job' => $id])->assertSuccessful();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'completed', 'run_id' => $job->run_id]);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'processed' => 201, 'status' => 'completed']);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => 8, 'processed' => 7, 'status' => 'running']);
        Http::assertSentCount(3);
    }

    public function test_lock_contention_and_abnormal_exit_recovery(): void
    {
        $this->companies(101); $id = $this->register(); $this->enable();
        $automationLock = app(FinancialAutomationLock::class); $handle = $automationLock->acquire();
        $this->assertNotFalse($handle);
        try { $this->artisan('dart:automation-run')->assertFailed(); } finally { $automationLock->release($handle); }
        $collector = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        $this->assertTrue(flock($collector, LOCK_EX | LOCK_NB));
        try { $this->artisan('dart:automation-run')->assertFailed(); } finally { flock($collector, LOCK_UN); fclose($collector); }
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'ready', 'attempts' => 0, 'run_id' => null]);
        // Simulate termination before run creation, then after the first committed batch.
        DB::table('financial_automation_jobs')->where('id', $id)->update(['status' => 'running', 'attempts' => 1]);
        $this->artisan('dart:automation-run')->assertSuccessful();
        $job = DB::table('financial_automation_jobs')->find($id);
        DB::table('financial_automation_jobs')->where('id', $id)->update(['status' => 'running', 'attempts' => 1]);
        DB::table('financial_sync_runs')->where('id', $job->run_id)->update(['status' => 'running']);
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseCount('financial_sync_runs', 1);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'status' => 'completed', 'processed' => 101]);
        Http::assertSentCount(2);
    }

    public function test_temporary_failures_are_delayed_and_retries_are_limited(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable();
        config()->set('financial_automation.max_attempts', 2);
        $this->mode = 'unavailable';
        $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'waiting', 'attempts' => 1, 'error_code' => 'unavailable']);
        $job = DB::table('financial_automation_jobs')->find($id);
        $this->assertNotNull($job->available_at);
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertSame(1, (int) DB::table('financial_automation_jobs')->find($id)->attempts);
        DB::table('financial_automation_jobs')->where('id', $id)->update(['available_at' => now()->subSecond()]);
        $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'failed', 'attempts' => 2, 'error_code' => 'unavailable']);
    }

    public function test_limit_waits_and_permanent_errors_stop(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable();
        $this->mode = 'limit'; $this->artisan('dart:automation-run')->assertFailed();
        $job = DB::table('financial_automation_jobs')->find($id);
        $this->assertSame('waiting', $job->status);
        $this->assertSame('limit', $job->error_code);
        $this->assertGreaterThan(now()->addHours(23)->timestamp, strtotime($job->available_at));
        DB::table('financial_automation_jobs')->where('id', $id)->update(['available_at' => now()->subSecond()]);
        $this->mode = 'invalid'; $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'failed', 'error_code' => 'invalid_response']);
        $this->artisan('dart:automation-control', ['action' => 'resume', 'job' => $id])->assertSuccessful();
        $this->mode = 'configuration'; $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'failed', 'error_code' => 'configuration']);
    }

    public function test_transient_error_resumes_the_same_run_after_the_wait(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable(); $this->mode = 'unavailable';
        $this->artisan('dart:automation-run')->assertFailed();
        $job = DB::table('financial_automation_jobs')->find($id);
        $this->assertSame('waiting', $job->status);
        DB::table('financial_automation_jobs')->where('id', $id)->update(['available_at' => now()->subSecond()]);
        $this->mode = 'ok'; $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseCount('financial_sync_runs', 1);
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'run_id' => $job->run_id, 'status' => 'completed']);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'status' => 'completed', 'processed' => 1]);
    }

    public function test_company_count_and_invalid_parameter_are_not_rate_limits(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable();
        foreach (['company_limit', 'bad_parameter'] as $mode) {
            $this->mode = $mode;
            $this->artisan('dart:automation-run')->assertFailed();
            $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'failed', 'error_code' => 'configuration', 'available_at' => null]);
            $this->artisan('dart:automation-control', ['action' => 'resume', 'job' => $id])->assertSuccessful();
        }
        Http::assertSentCount(2);
    }

    public function test_storage_checks_fail_closed(): void
    {
        $guard = app(FinancialAutomationStorageGuard::class);
        $this->assertNull($guard->check());
        config()->set('financial_automation.min_filesystem_free_bytes', PHP_INT_MAX);
        $this->assertSame('filesystem_full', $guard->check());
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.min_quota_free_bytes', 1000000);
        $this->assertSame('quota_full', $guard->check());
        config()->set('financial_automation.min_quota_free_bytes', 1);
        rewind($this->quotaFile); ftruncate($this->quotaFile, 0);
        fwrite($this->quotaFile, json_encode(['used_bytes' => 100, 'limit_bytes' => 1000000, 'measured_at' => time() - 3600])); fflush($this->quotaFile);
        $this->assertNull($guard->check());
        config()->set('financial_automation.quota_report_path', '/missing/financial-quota');
        $this->assertNull($guard->check());
        $id = $this->register(); $this->enable();
        config()->set('financial_automation.max_database_bytes', 1);
        $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'paused', 'error_code' => 'database_full', 'run_id' => null]);
        Http::assertNothingSent();
    }

    public function test_missing_resource_thresholds_are_not_assumed_safe(): void
    {
        $id = $this->register(); $this->enable();
        config()->set('financial_automation.max_database_bytes', null);
        $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'paused', 'error_code' => 'configuration', 'run_id' => null]);
        Http::assertNothingSent();
    }

    public function test_resource_exhaustion_during_batch_rolls_back_before_resume(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable(); $this->mode = 'valid';
        $checks = 0;
        $this->mock(FinancialAutomationStorageGuard::class, function ($mock) use (&$checks) {
            $mock->shouldReceive('check')->andReturnUsing(function () use (&$checks) {
                return ++$checks >= 5 ? 'filesystem_full' : null;
            });
        });
        $this->artisan('dart:automation-run')->assertFailed();
        $job = DB::table('financial_automation_jobs')->find($id);
        $this->assertSame('paused', $job->status);
        $this->assertSame('filesystem_full', $job->error_code);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'processed' => 0, 'status' => 'interrupted']);
        $this->assertDatabaseCount('financial_snapshots', 0);
        $this->assertDatabaseCount('quarterly_screener_values', 0);
        $this->assertDatabaseCount('financial_sync_failures', 0);
        $this->app->forgetInstance(FinancialAutomationStorageGuard::class);
        $this->artisan('dart:automation-control', ['action' => 'resume', 'job' => $id])->assertSuccessful();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseCount('financial_sync_runs', 1);
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'run_id' => $job->run_id, 'status' => 'completed']);
    }

    public function test_data_errors_stop_without_recollecting_a_completed_run(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable(); $this->mode = 'data';
        $this->artisan('dart:automation-run')->assertFailed();
        $job = DB::table('financial_automation_jobs')->find($id);
        $this->assertSame('data_error', $job->error_code);
        $this->assertSame('failed', $job->status);
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $job->run_id, 'status' => 'completed', 'failed' => 2]);
        $this->assertDatabaseHas('financial_sync_failures', ['run_id' => $job->run_id, 'reason' => 'year_mismatch']);
        $this->artisan('dart:automation-control', ['action' => 'resume', 'job' => $id])->assertFailed();
        $this->artisan('dart:automation-run')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_malformed_json_is_a_permanent_data_error(): void
    {
        $this->companies(1); $id = $this->register(); $this->enable(); $this->mode = 'invalid_json';
        $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'failed', 'error_code' => 'invalid_response']);
        Http::assertSentCount(1);
    }

    public function test_repeated_crashes_stop_without_starting_another_run(): void
    {
        $id = $this->register(); $this->enable();
        DB::table('financial_automation_jobs')->where('id', $id)->update(['status' => 'running', 'attempts' => 3]);
        $this->artisan('dart:automation-run')->assertFailed();
        $this->assertDatabaseHas('financial_automation_jobs', ['id' => $id, 'status' => 'failed', 'error_code' => 'recovery_exhausted']);
        $this->assertDatabaseCount('financial_sync_runs', 0);
        Http::assertNothingSent();
    }

    public function test_automated_collection_keeps_quarter_and_screener_calculations(): void
    {
        $this->companies(1); $this->enable(); $this->mode = 'valid';
        foreach (['11011', '11014'] as $report) {
            $this->artisan('dart:automation-register', ['year' => '2025', 'report' => $report])->assertSuccessful();
            $this->artisan('dart:automation-run')->assertSuccessful();
        }
        $this->assertDatabaseHas('financial_automation_jobs', ['year' => 2025, 'report' => '11014', 'status' => 'completed']);
        $quarterRun = DB::table('financial_automation_jobs')->where('year', 2025)->where('report', '11014')->value('run_id');
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $quarterRun, 'failed' => 0, 'missing' => 1]);
        $this->assertDatabaseHas('financial_sync_failures', ['run_id' => $quarterRun, 'scope' => 'OFS', 'reason' => 'missing']);
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 4, 'basis' => 'quarter', 'revenue_value' => '300', 'source' => 'derived_annual_minus_q3']);
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 3, 'basis' => 'cumulative', 'revenue_value' => '700']);
    }
}
