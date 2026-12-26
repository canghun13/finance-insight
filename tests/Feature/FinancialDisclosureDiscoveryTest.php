<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialDisclosureDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private $quotaFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 1, 10)->startOfDay());
        config()->set('financial_automation.discovery_enabled', true);
        config()->set('financial_automation.discovery_start_date', '2026-01-01');
        config()->set('financial_automation.discovery_window_days', 7);
        config()->set('financial_automation.discovery_overlap_days', 2);
        config()->set('financial_automation.discovery_page_size', 1);
        config()->set('financial_automation.discovery_max_calls', 1);
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
        config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
        $this->quotaFile = tmpfile();
        fwrite($this->quotaFile, json_encode(['status' => 'ok', 'method' => 'home_du_plus_mariadb_estimate', 'used_bytes' => 100, 'home_bytes' => 80, 'database_bytes' => 10, 'correction_bytes' => 10, 'limit_bytes' => 1000000, 'database_connection' => 'mysql', 'databases' => ['fixture'], 'measured_at' => time()]));
        fflush($this->quotaFile);
        config()->set('financial_automation.quota_report_path', stream_get_meta_data($this->quotaFile)['uri']);
        config()->set('financial_automation.quota_report_max_age_seconds', 900);
        config()->set('financial_automation.min_quota_free_bytes', 1);
        config()->set('financial_automation.quota_limit_bytes', 1000000);
        config()->set('financial_automation.quota_correction_bytes', 10);
        config()->set('financial_automation.quota_mysql_connection', 'mysql');
        config()->set('financial_automation.quota_mysql_databases', 'fixture');
        $this->app->instance(\App\Services\FinancialAccountStorageReport::class, new class extends \App\Services\FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
        });
        config()->set('services.dart.key', 'fixture');
        $this->mock(\App\Services\FinancialFiscalReview::class, function ($mock) {
            $mock->shouldReceive('run')->andReturnNull();
            $mock->shouldReceive('closingMonth')->andReturnUsing(fn ($event) => app(\App\Services\DartReadService::class)->cachedClosingMonth($event->corp_code));
        });
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        @unlink(stream_get_meta_data($this->quotaFile)['uri'].'.lock');
        fclose($this->quotaFile);
        parent::tearDown();
    }

    public function test_refresh_failure_does_not_create_discovery_cursor(): void
    {
        $this->app->instance(\App\Services\FinancialAccountStorageReport::class, new class extends \App\Services\FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { throw new \RuntimeException('database_measurement'); }
        });
        Http::fake();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseCount('financial_discovery_cursors', 0);
        $this->assertDatabaseCount('financial_discovery_runs', 0);
        Http::assertNothingSent();
    }

    public function test_missing_report_blocks_discovery_without_dart_calls(): void
    {
        config()->set('financial_automation.quota_report_path', '/missing/financial-quota');
        Http::fake();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseCount('financial_disclosure_events', 0);
        Http::assertNothingSent();
    }

    public function test_command_records_pages_resumes_and_updates_receipt(): void
    {
        $company = Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        Cache::put('dart-read:v1:company:12345678', ['data' => ['acc_mt' => '12'], 'fresh_until' => now()->timestamp + 100, 'expires_at' => now()->timestamp + 100], 100);
        Http::fake(fn ($request) => Http::response(['status' => '000', 'page_no' => (int) $request['page_no'], 'page_count' => 1, 'total_count' => 2, 'total_page' => 2, 'list' => [[
            'corp_code' => $request['page_no'] === '1' ? '12345678' : '99999999', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2025.03)', 'rcept_no' => $request['page_no'] === '1' ? '20260101000001' : '20260102000001', 'rcept_dt' => $request['page_no'] === '1' ? '20260101' : '20260102', 'rm' => '',
        ]]]));
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260101000001', 'company_id' => $company->id, 'status' => 'candidate', 'year' => 2025, 'report' => '11013']);
        $this->assertDatabaseHas('financial_discovery_runs', ['next_page' => 2, 'status' => 'running']);
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A003', 'completed_through' => null]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260102000001', 'reason' => 'company_missing']);
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A003', 'completed_through' => '2026-01-07', 'active_run_id' => null]);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('financial_auto_targets', ['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'status' => 'ready']);
    }

    public function test_upstream_limit_and_resource_failure_never_advance_cursor(): void
    {
        Http::fake(['*' => Http::response(['status' => '020'])]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseHas('financial_discovery_runs', ['status' => 'paused', 'error_code' => 'upstream_limit', 'next_page' => 1]);
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A003', 'completed_through' => null]);
        config()->set('financial_automation.max_database_bytes', 1);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseHas('financial_discovery_runs', ['status' => 'paused', 'error_code' => 'database_full', 'next_page' => 1]);
        Http::assertSentCount(1);
    }

    public function test_overlap_updates_remarks_and_unknown_fiscal_period_is_held(): void
    {
        Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        $corrected = false;
        Http::fake(function () use (&$corrected) { return Http::response(['status' => '000', 'page_no' => 1, 'page_count' => 1, 'total_count' => 1, 'total_page' => 1, 'list' => [[
            'corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2025.03)', 'rcept_no' => '20260106000001', 'rcept_dt' => '20260106', 'rm' => $corrected ? '철' : '',
        ]]]); });
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260106000001', 'reason' => 'fiscal_period_unknown']);
        $corrected = true;
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseCount('financial_disclosure_events', 1);
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260106000001', 'reason' => 'withdrawn', 'remarks' => '철']);
        Http::assertSentCount(2);
    }

    public function test_empty_response_completes_and_stale_cache_is_not_used_on_error(): void
    {
        Http::fake(fn ($request) => $request['pblntf_detail_ty'] === 'A001' ? Http::response(['status' => '013']) : Http::response([], 503));
        $this->artisan('dart:discover-financials', ['type' => 'A001'])->assertSuccessful();
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A001', 'completed_through' => '2026-01-07']);
        $params = ['bgn_de' => '20260101', 'end_de' => '20260107', 'pblntf_ty' => 'A', 'pblntf_detail_ty' => 'A002', 'last_reprt_at' => 'N', 'sort' => 'date', 'sort_mth' => 'asc', 'page_no' => '1', 'page_count' => '1'];
        Cache::put('dart-disclosures:v1:query:'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR)), ['data' => ['items' => [], 'pagination' => ['page_no' => 1, 'page_count' => 1, 'total_page' => 1]], 'fetched_at' => now()->timestamp - 100, 'fresh_until' => now()->timestamp - 1, 'expires_at' => now()->timestamp + 100], 100);
        $this->artisan('dart:discover-financials', ['type' => 'A002'])->assertFailed();
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A002', 'completed_through' => null]);
        $this->assertDatabaseHas('financial_discovery_runs', ['detail_type' => 'A002', 'error_code' => 'upstream_unavailable']);
    }

    public function test_resource_failure_during_page_write_rolls_back_events_and_cursor(): void
    {
        $checks = 0;
        $this->mock(\App\Services\FinancialAutomationStorageGuard::class, function ($mock) use (&$checks) {
            $mock->shouldReceive('check')->andReturnUsing(function () use (&$checks) { return ++$checks === 3 ? 'database_full' : null; });
        });
        Http::fake(['*' => Http::response(['status' => '000', 'page_no' => 1, 'page_count' => 1, 'total_count' => 1, 'total_page' => 1, 'list' => [[
            'corp_code' => '99999999', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2026.03)', 'rcept_no' => '20260101000001', 'rcept_dt' => '20260101', 'rm' => '',
        ]]])]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseCount('financial_disclosure_events', 0);
        $this->assertDatabaseHas('financial_discovery_runs', ['detail_type' => 'A003', 'next_page' => 1, 'error_code' => 'database_full']);
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A003', 'completed_through' => null]);
    }

    public function test_mismatched_request_does_not_claim_receipt_and_duplicate_preserves_first_run(): void
    {
        Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        Cache::put('dart-read:v1:company:12345678', ['data' => ['acc_mt' => '12'], 'fresh_until' => now()->timestamp + 100, 'expires_at' => now()->timestamp + 100], 100);
        Http::fake(fn () => Http::response(['status' => '000', 'page_no' => 1, 'page_count' => 1, 'total_count' => 1, 'total_page' => 1, 'list' => [[
            'corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2025.03)', 'rcept_no' => '20260106000001', 'rcept_dt' => '20260106', 'rm' => '',
        ]]]));
        $this->artisan('dart:discover-financials', ['type' => 'A002'])->assertSuccessful();
        $this->assertDatabaseCount('financial_disclosure_events', 0);
        $this->assertDatabaseHas('financial_discovery_runs', ['detail_type' => 'A002', 'response_count' => 1, 'mismatch_count' => 1]);
        $status = \Illuminate\Support\Facades\Artisan::call('dart:discover-financials', ['type' => 'A003']);
        $this->assertSame(0, $status, \Illuminate\Support\Facades\Artisan::output());
        $first = DB::table('financial_disclosure_events')->first();
        $this->assertSame('A003', $first->detail_type);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertSame($first->discovery_run_id, DB::table('financial_disclosure_events')->first()->discovery_run_id);
        $this->assertDatabaseHas('financial_discovery_runs', ['detail_type' => 'A003', 'duplicate_count' => 1, 'candidate_count' => 1]);
    }

    public function test_conflicting_receipt_is_held_and_reassessment_cannot_clear_it(): void
    {
        Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        Cache::put('dart-read:v1:company:12345678', ['data' => ['acc_mt' => '12'], 'fresh_until' => now()->timestamp + 100, 'expires_at' => now()->timestamp + 100], 100);
        $name = '분기보고서 (2025.03)';
        Http::fake(function () use (&$name) { return Http::response(['status' => '000', 'page_no' => 1, 'page_count' => 1, 'total_count' => 1, 'total_page' => 1, 'list' => [[
            'corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => $name, 'rcept_no' => '20260106000001', 'rcept_dt' => '20260106', 'rm' => '',
        ]]]); });
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $name = '[기재정정]분기보고서 (2025.03)';
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260106000001', 'report_name' => '분기보고서 (2025.03)', 'status' => 'held', 'reason' => 'receipt_conflict']);
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'held', 'reason' => 'receipt_conflict']);
        $this->artisan('dart:reassess-financial-events')->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260106000001', 'reason' => 'receipt_conflict']);
    }

    public function test_new_year_delayed_submission_and_correction_are_classified_end_to_end(): void
    {
        Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        Cache::put('dart-read:v1:company:12345678', ['data' => ['acc_mt' => '12'], 'fresh_until' => now()->timestamp + 100, 'expires_at' => now()->timestamp + 100], 100);
        config()->set('financial_automation.discovery_page_size', 3);
        Http::fake(['*' => Http::response(['status' => '000', 'page_no' => 1, 'page_count' => 3, 'total_count' => 3, 'total_page' => 1, 'list' => [
            ['corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2026.03)', 'rcept_no' => '20260101000001', 'rcept_dt' => '20260101', 'rm' => ''],
            ['corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2024.03)', 'rcept_no' => '20260102000001', 'rcept_dt' => '20260102', 'rm' => ''],
            ['corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => '[기재정정]분기보고서 (2025.03)', 'rcept_no' => '20260103000001', 'rcept_dt' => '20260103', 'rm' => ''],
        ]])]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['year' => 2026, 'report' => '11013', 'status' => 'ready']);
        $this->assertDatabaseHas('financial_auto_targets', ['year' => 2024, 'report' => '11013', 'status' => 'ready']);
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20260103000001', 'reason' => 'correction']);
        $this->assertDatabaseCount('financial_auto_targets', 2);
    }
}
