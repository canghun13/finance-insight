<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\FinancialFiscalReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialFiscalReviewTest extends TestCase
{
    use RefreshDatabase;

    private $quotaFile;
    private string $month = '12';
    private string $receipt = '20250403000001';
    private string $period = '2025.01.01 ~ 2025.03.31';
    private bool $limit = false;
    private string $companyArchive = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2025, 4, 10)->startOfDay());
        $this->quotaFile = tmpfile();
        fwrite($this->quotaFile, json_encode(['status' => 'ok', 'method' => 'home_du_plus_mariadb_estimate', 'used_bytes' => 100, 'home_bytes' => 80, 'database_bytes' => 10, 'correction_bytes' => 10, 'limit_bytes' => 1000000, 'database_connection' => 'mysql', 'databases' => ['fixture'], 'measured_at' => time()]));
        fflush($this->quotaFile);
        foreach (['discovery_enabled' => true, 'enabled' => true, 'discovery_start_date' => '2025-04-01', 'discovery_window_days' => 7, 'discovery_overlap_days' => 2, 'discovery_page_size' => 20, 'discovery_max_calls' => 1, 'quota_report_path' => stream_get_meta_data($this->quotaFile)['uri'], 'min_quota_free_bytes' => 1, 'min_filesystem_free_bytes' => 1, 'max_database_bytes' => PHP_INT_MAX, 'max_memory_bytes' => PHP_INT_MAX, 'quota_report_max_age_seconds' => 900, 'quota_limit_bytes' => 1000000, 'quota_correction_bytes' => 10, 'quota_mysql_connection' => 'mysql', 'quota_mysql_databases' => 'fixture'] as $key => $value) config()->set('financial_automation.'.$key, $value);
        config()->set('services.dart.key', 'fixture');
        $this->app->instance(\App\Services\FinancialAccountStorageReport::class, new class extends \App\Services\FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
        });
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'corpCode.xml')) return Http::response($this->companyArchive);
            if (str_contains($request->url(), 'corpList.do')) {
                $markets = ['stockMkt' => ['유가', '000001'], 'kosdaqMkt' => ['코스닥', '123456'], 'konexMkt' => ['코넥스', '000003']];
                [$market, $code] = $markets[$request['marketType']];
                return Http::response('<table><tr><th>회사명</th><th>시장구분</th><th>종목코드</th></tr><tr><td>Fixture</td><td>'.$market.'</td><td>'.$code.'</td></tr></table>');
            }
            if (str_contains($request->url(), 'list.json')) return $request['bgn_de'] > '20250403' ? Http::response(['status' => '013']) : Http::response(['status' => '000', 'page_no' => 1, 'page_count' => 20, 'total_count' => 1, 'total_page' => 1, 'list' => [['corp_code' => '12345678', 'corp_name' => 'Fixture', 'report_nm' => '분기보고서 (2025.03)', 'rcept_no' => '20250403000001', 'rcept_dt' => '20250403', 'rm' => '']]]);
            if (str_contains($request->url(), 'company.json')) return $this->limit ? Http::response(['status' => '020']) : Http::response(['status' => '000', 'corp_name' => 'Fixture', 'acc_mt' => $this->month]);
            if (str_contains($request->url(), 'fnlttMultiAcnt.json')) return Http::response(['status' => '000', 'list' => $this->rows()]);
            throw new \RuntimeException('Unexpected HTTP request');
        });
    }

    protected function tearDown(): void
    {
        @unlink(stream_get_meta_data($this->quotaFile)['uri'].'.lock');
        fclose($this->quotaFile);
        parent::tearDown();
    }

    private function company(): void
    {
        Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
    }

    private function rows(): array
    {
        $rows = [];
        foreach (['CFS', 'OFS'] as $scope) foreach (['매출액', '영업이익', '당기순이익', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'] as $i => $name) {
            $rows[] = ['corp_code' => '12345678', 'bsns_year' => '2025', 'reprt_code' => '11013', 'fs_div' => $scope, 'sj_div' => $i < 3 ? 'IS' : 'BS', 'account_nm' => $name, 'currency' => 'KRW', 'rcept_no' => $this->receipt, 'thstrm_amount' => '100', 'thstrm_add_amount' => '100', 'frmtrm_amount' => '80', 'frmtrm_add_amount' => '80', 'thstrm_dt' => $i < 3 ? $this->period : '2025.03.31 현재', 'frmtrm_dt' => $i < 3 ? '2024.01.01 ~ 2024.03.31' : '2024.12.31 현재'];
        }
        return $rows;
    }

    public function test_discovery_fetches_evidence_reassesses_and_collects_with_http_fake(): void
    {
        $this->company();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_fiscal_observations', ['corp_code' => '12345678', 'closing_month' => 12, 'source' => 'dart_company']);
        $this->assertDatabaseHas('financial_fiscal_reviews', ['status' => 'verified']);
        $this->assertDatabaseHas('financial_disclosure_events', ['receipt' => '20250403000001', 'year' => 2025, 'report' => '11013', 'status' => 'candidate']);
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'ready']);
        Http::assertSentCount(3);
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'completed']);
        $this->assertDatabaseCount('financial_snapshots', 2);
        Http::assertSentCount(4);
    }

    public function test_missing_company_is_recovered_when_existing_sync_adds_it(): void
    {
        config()->set('services.dart.minimum_companies', 1);
        config()->set('services.krx.minimum_companies', 3);
        config()->set('services.krx.minimum_by_market', ['KOSPI' => 1, 'KOSDAQ' => 1, 'KONEX' => 1]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['reason' => 'company_missing']);
        $this->companyArchive = 'invalid archive';
        $this->artisan('dart:sync-companies')->assertFailed();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['reason' => 'company_missing']);
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $path = tempnam(sys_get_temp_dir(), 'dart-company-fixture-');
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('CORPCODE.xml', '<result><list><corp_code>87654321</corp_code><corp_name>Other</corp_name><stock_code>654321</stock_code><modify_date>20250101</modify_date></list></result>');
        $zip->close();
        $this->companyArchive = file_get_contents($path);
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['reason' => 'company_missing']);
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        $zip->addFromString('CORPCODE.xml', '<result><list><corp_code>12345678</corp_code><corp_name>Fixture</corp_name><stock_code>123456</stock_code><modify_date>20250101</modify_date></list></result>');
        $zip->close();
        $this->companyArchive = file_get_contents($path);
        unlink($path);
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $this->assertSame(1, Company::where('is_active', true)->count());
        $this->assertDatabaseHas('companies', ['corp_code' => '12345678', 'is_active' => true, 'is_krx_listed' => false]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_disclosure_events', ['reason' => 'company_missing']);
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $this->artisan('krx:sync-listed')->assertSuccessful();
        $this->artisan('krx:sync-listed')->assertSuccessful();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'ready']);
        $this->assertDatabaseHas('financial_disclosure_events', ['status' => 'candidate', 'reason' => null]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseCount('financial_auto_targets', 1);
    }

    public function test_period_or_receipt_mismatch_stays_held_with_bounded_retry(): void
    {
        $this->company(); $this->period = '2024.07.01 ~ 2025.03.31';
        config()->set('financial_automation.max_attempts', 1);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_fiscal_reviews', ['status' => 'exhausted', 'attempts' => 1]);
        $this->assertDatabaseHas('financial_disclosure_events', ['reason' => 'fiscal_period_unknown']);
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $event = DB::table('financial_disclosure_events')->first();
        $this->period = '2025.01.01 ~ 2025.03.31'; $this->receipt = '20250404000001';
        $this->assertFalse(app(FinancialFiscalReview::class)->matchesPeriod($this->rows(), $event, 2025, '11013'));
        $this->receipt = '20250403000001';
        $event->received_on = '2025-03-01';
        $this->assertFalse(app(FinancialFiscalReview::class)->matchesPeriod($this->rows(), $event, 2025, '11013'));
    }

    public function test_non_december_and_provider_limit_do_not_collect(): void
    {
        $this->company(); $this->month = '03';
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $this->assertDatabaseHas('financial_fiscal_reviews', ['status' => 'exhausted']);
        Http::assertSentCount(2);
    }

    public function test_rate_limit_stops_review_and_collection_queues(): void
    {
        $this->company(); $this->limit = true;
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseHas('financial_discovery_provider_state', ['id' => 1]);
        $this->artisan('dart:automation-run')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_fresh_ui_cache_is_not_used_as_historical_evidence(): void
    {
        $this->company();
        \Illuminate\Support\Facades\Cache::put('dart-read:v1:company:12345678', ['data' => ['acc_mt' => '03'], 'fresh_until' => now()->timestamp + 100, 'expires_at' => now()->timestamp + 100], 100);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_fiscal_observations', ['closing_month' => 12]);
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'ready']);
        Http::assertSentCount(3);
    }

    public function test_changed_closing_month_invalidates_existing_candidate(): void
    {
        $this->company();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        DB::table('financial_fiscal_observations')->insert(['corp_code' => '12345678', 'closing_month' => 3, 'source' => 'dart_company', 'observed_at' => now()]);
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'held', 'reason' => 'fiscal_period_unknown']);
        $this->assertDatabaseCount('financial_snapshots', 0);
    }

    public function test_stale_observation_is_refreshed_before_collection(): void
    {
        $this->company();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        DB::table('financial_fiscal_observations')->update(['observed_at' => now()->subDays(31)]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseCount('financial_fiscal_observations', 2);
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'ready']);
        Http::assertSentCount(6);
    }

    public function test_single_call_budget_makes_progress_across_scheduled_invocations(): void
    {
        $this->company();
        config()->set('financial_automation.discovery_review_calls', 1);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseCount('financial_fiscal_observations', 1);
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'ready']);
    }

    public function test_resource_failure_prevents_additional_requests(): void
    {
        $this->company(); $checks = 0;
        $this->mock(\App\Services\FinancialAutomationStorageGuard::class, function ($mock) use (&$checks) {
            $mock->shouldReceive('check')->andReturnUsing(function () use (&$checks) { return ++$checks >= 4 ? 'database_full' : null; });
        });
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertFailed();
        $this->assertDatabaseCount('financial_fiscal_observations', 0);
        Http::assertSentCount(1);
    }

    public function test_changed_receipt_after_review_never_overwrites_snapshots(): void
    {
        $this->company();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->receipt = '20250404000001';
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'failed', 'reason' => 'receipt_mismatch']);
        $this->assertDatabaseCount('financial_snapshots', 0);
    }

    public function test_legacy_ready_target_is_held_until_proof_is_acquired(): void
    {
        $this->company();
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        DB::table('financial_fiscal_reviews')->delete();
        $this->artisan('dart:automation-run')->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'held', 'reason' => 'fiscal_period_unknown']);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'ready', 'reason' => null]);
    }

    public function test_verified_existing_complete_snapshots_are_not_recollected(): void
    {
        $this->company();
        $company = Company::first();
        foreach (['CFS', 'OFS'] as $scope) DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'scope' => $scope, 'receipt' => '20250403000001', 'accounts' => '{}', 'complete' => true, 'collected_at' => now()]);
        $this->artisan('dart:discover-financials', ['type' => 'A003'])->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['status' => 'held', 'reason' => 'already_collected']);
        $this->artisan('dart:automation-run')->assertSuccessful();
        Http::assertSentCount(3);
    }
}
