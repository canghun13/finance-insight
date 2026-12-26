<?php

namespace Tests\Feature;

use App\Services\FinancialAutomationLock;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use ZipArchive;

class SyncCompaniesAutomationTest extends TestCase
{
    use RefreshDatabase;

    private string $reportPath;
    private string $mode = 'ok';
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->reportPath = tempnam(sys_get_temp_dir(), 'company-report-');
        config()->set('financial_automation.enabled', true);
        config()->set('financial_automation.quota_report_path', $this->reportPath);
        config()->set('financial_automation.quota_report_max_age_seconds', 900);
        config()->set('financial_automation.quota_limit_bytes', 1000000000);
        config()->set('financial_automation.quota_correction_bytes', 0);
        config()->set('financial_automation.quota_mysql_connection', 'mysql');
        config()->set('financial_automation.quota_mysql_databases', 'fixture');
        config()->set('financial_automation.min_quota_free_bytes', 1);
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
        config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
        config()->set('services.dart.key', 'fixture');
        config()->set('services.dart.minimum_companies', 1);
        config()->set('services.krx.minimum_companies', 3);
        config()->set('services.krx.minimum_by_market', ['KOSPI' => 1, 'KOSDAQ' => 1, 'KONEX' => 1]);
        $this->app->instance(FinancialAccountStorageReport::class, new class extends FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { return ['home_bytes' => 80, 'database_bytes' => 10]; }
        });
        $path = tempnam(sys_get_temp_dir(), 'company-zip-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('CORPCODE.xml', '<result><list><corp_code>00000001</corp_code><corp_name>Updated</corp_name><stock_code>005930</stock_code><modify_date>20250101</modify_date></list></result>');
        $zip->close();
        $body = file_get_contents($path);
        unlink($path);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($body) {
            $dart = str_contains($request->url(), 'opendart.fss.or.kr');
            $this->requests[] = $dart ? 'dart' : 'krx';
            if ($dart) return $this->mode === 'dart_failure' ? Http::response('error', 400) : Http::response($body);
            if ($this->mode === 'krx_failure') return Http::response('error', 400);
            $markets = ['stockMkt' => ['유가', '005930'], 'kosdaqMkt' => ['코스닥', '000002'], 'konexMkt' => ['코넥스', '000003']];
            [$market, $code] = $markets[$request['marketType']];
            return Http::response('<html><table><tr><th>회사명</th><th>시장구분</th><th>종목코드</th></tr><tr><td>회사</td><td>'.$market.'</td><td>'.$code.'</td></tr></table></html>');
        });
    }

    protected function tearDown(): void
    {
        @unlink($this->reportPath.'.lock');
        @unlink($this->reportPath);
        parent::tearDown();
    }

    private function assertLocksReleased(): void
    {
        $lock = app(FinancialAutomationLock::class);
        $handle = $lock->acquire();
        $this->assertNotFalse($handle);
        $lock->release($handle);
        $report = fopen($this->reportPath.'.lock', 'c');
        $this->assertTrue(flock($report, LOCK_EX | LOCK_NB));
        flock($report, LOCK_UN);
        fclose($report);
    }

    public function test_success_runs_dart_before_all_krx_markets_and_releases_locks(): void
    {
        $this->artisan('dart:automation-sync-companies')->assertSuccessful();
        $this->assertSame(['dart', 'krx', 'krx', 'krx'], $this->requests);
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'corp_name' => 'Updated', 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
        $this->assertLocksReleased();
    }

    public function test_insufficient_reserve_blocks_providers_and_releases_locks(): void
    {
        config()->set('financial_automation.min_quota_free_bytes', 800000000);
        $this->artisan('dart:automation-sync-companies')->assertFailed();
        $this->assertSame([], $this->requests);
        $this->assertLocksReleased();
    }

    public function test_database_growth_during_sync_stops_further_work(): void
    {
        $this->app->instance(FinancialAutomationStorageGuard::class, new class extends FinancialAutomationStorageGuard {
            private int $calls = 0;
            public function measurements(): array
            {
                $values = parent::measurements();
                if (++$this->calls >= 5) $values['database_bytes'] += 1000000000;
                return $values;
            }
        });
        $this->artisan('dart:automation-sync-companies')->assertFailed();
        $this->assertNotContains('krx', $this->requests);
        $this->assertDatabaseCount('companies', 0);
        $this->assertLocksReleased();
    }

    public function test_temporary_file_growth_stops_sync_before_database_changes(): void
    {
        $this->app->instance(FinancialAutomationStorageGuard::class, new class extends FinancialAutomationStorageGuard {
            private int $calls = 0;
            public function measurements(): array
            {
                $values = parent::measurements();
                if (++$this->calls >= 5) $values['quota_free_bytes'] = 2;
                return $values;
            }
        });
        $this->artisan('dart:automation-sync-companies')->assertFailed();
        $this->assertSame(['dart'], $this->requests);
        $this->assertDatabaseCount('companies', 0);
        $this->assertLocksReleased();
    }

    public function test_elapsed_time_during_report_measurement_blocks_providers(): void
    {
        config()->set('financial_automation.company_sync_max_seconds', 1);
        $this->app->instance(FinancialAccountStorageReport::class, new class extends FinancialAccountStorageReport {
            protected function runWorker(int $timeout): array { usleep(1100000); return ['home_bytes' => 80, 'database_bytes' => 10]; }
        });
        $this->artisan('dart:automation-sync-companies')->assertFailed();
        $this->assertSame([], $this->requests);
        $this->assertLocksReleased();
    }

    public function test_dart_failure_skips_krx_and_next_run_recovers(): void
    {
        $this->mode = 'dart_failure';
        $this->artisan('dart:automation-sync-companies')->assertFailed();
        $this->assertSame(['dart'], $this->requests);
        $this->assertLocksReleased();
        $this->mode = 'ok';
        $this->artisan('dart:automation-sync-companies')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'is_krx_listed' => true]);
        $this->assertLocksReleased();
    }

    public function test_krx_failure_preserves_committed_dart_and_next_run_recovers(): void
    {
        $this->mode = 'krx_failure';
        $this->artisan('dart:automation-sync-companies')->assertFailed();
        $this->assertSame(['dart', 'krx'], $this->requests);
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'corp_name' => 'Updated', 'is_active' => true, 'is_krx_listed' => false]);
        $this->assertLocksReleased();
        $this->mode = 'ok';
        $this->artisan('dart:automation-sync-companies')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'is_krx_listed' => true]);
        $this->assertLocksReleased();
    }
    public function test_disabled_and_busy_automation_never_calls_providers(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        config()->set('financial_automation.enabled', false);
        $this->artisan('dart:automation-sync-companies')->assertSuccessful();
        config()->set('financial_automation.enabled', true);
        $lock = app(FinancialAutomationLock::class);
        $handle = $lock->acquire();
        $this->assertNotFalse($handle);
        try {
            $this->artisan('dart:automation-sync-companies')->assertFailed();
        } finally {
            $lock->release($handle);
        }
        Http::assertNothingSent();
    }
}
