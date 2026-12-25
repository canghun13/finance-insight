<?php

namespace Tests\Feature;

use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class FinancialAccountStorageReportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/finance-report-test-'.bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
        $this->path = $this->dir.'/report.json';
        config()->set('financial_automation.quota_report_path', $this->path);
        config()->set('financial_automation.quota_limit_bytes', 1000);
        config()->set('financial_automation.quota_correction_bytes', 50);
        config()->set('financial_automation.quota_mysql_connection', 'fixture');
        config()->set('financial_automation.quota_mysql_databases', 'db_a,db_b');
        config()->set('financial_automation.quota_report_max_age_seconds', 60);
        config()->set('financial_automation.min_quota_free_bytes', 100);
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
        config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) unlink($file);
        rmdir($this->dir);
        parent::tearDown();
    }

    private function fake(array|\Throwable $result): FinancialAccountStorageReport
    {
        return new class($result) extends FinancialAccountStorageReport {
            public function __construct(private array|\Throwable $result) {}
            protected function runWorker(int $timeout): array { if ($this->result instanceof \Throwable) throw $this->result; return $this->result; }
        };
    }

    public function test_worker_uses_target_directory_and_does_not_inherit_parent_settings(): void
    {
        $artisan = $this->dir.'/artisan';
        file_put_contents($artisan, <<<'PHP'
<?php
echo json_encode(['cwd' => getcwd(), 'args' => array_slice($argv, 1), 'db' => getenv('DB_CONNECTION'),
    'app' => getenv('APP_ENV'), 'cache' => getenv('APP_CONFIG_CACHE'), 'home' => getenv('HOME')]);
PHP);
        $previous = [];
        foreach (['DB_CONNECTION' => 'parent-sqlite', 'APP_ENV' => 'parent-app', 'APP_CONFIG_CACHE' => '/parent-cache'] as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        try {
            config()->set('financial_automation.quota_worker_artisan', $artisan);
            $service = new class extends FinancialAccountStorageReport { public function worker(): array { return $this->runWorker(10); } };
            $result = $service->worker();
            $this->assertSame(realpath($this->dir), realpath($result['cwd']));
            $this->assertSame(['dart:storage-report', '--worker'], $result['args']);
            $this->assertFalse($result['db']);
            $this->assertFalse($result['app']);
            $this->assertFalse($result['cache']);
            $this->assertSame(getenv('HOME'), $result['home']);
        } finally {
            foreach ($previous as $name => $value) $value === false ? putenv($name) : putenv($name.'='.$value);
        }
    }

    public function test_worker_rejects_relative_missing_and_non_artisan_paths(): void
    {
        $service = new class extends FinancialAccountStorageReport { public function worker(): array { return $this->runWorker(1); } };
        foreach (['artisan', $this->dir.'/missing/artisan', $this->dir.'/other'] as $path) {
            config()->set('financial_automation.quota_worker_artisan', $path);
            try { $service->worker(); $this->fail('Expected invalid worker path'); }
            catch (RuntimeException $e) { $this->assertSame('configuration', $e->getMessage()); }
        }
    }

    public function test_measurement_worker_does_not_inherit_report_lock_descriptor(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! is_dir('/proc/self/fd')) $this->markTestSkipped('Requires Linux procfs.');
        file_put_contents($this->dir.'/artisan', <<<'PHP'
<?php
$target = realpath(__DIR__.'/report.json.lock');
$leaked = false;
foreach (glob('/proc/self/fd/*') ?: [] as $fd) {
    $path = @readlink($fd);
    if ($path !== false && $path === $target) $leaked = true;
}
file_put_contents(__DIR__.'/worker-result', $leaked ? 'leaked' : 'closed');
echo json_encode(['home_bytes' => 500, 'database_bytes' => 100]);
PHP);
        config()->set('financial_automation.quota_worker_artisan', $this->dir.'/artisan');
        $lease = app(FinancialAccountStorageReport::class)->beginExecution();
        try {
            $this->assertTrue($lease->isActive());
            $this->assertSame('closed', file_get_contents($this->dir.'/worker-result'));
        } finally { $lease->release(); }
    }

    public function test_execution_lease_holds_lock_until_released(): void
    {
        $service = $this->fake(['home_bytes' => 500, 'database_bytes' => 100]);
        $lease = $service->beginExecution();
        $this->assertTrue($lease->isActive());
        try { $service->beginExecution(); $this->fail('Expected busy'); }
        catch (RuntimeException $e) { $this->assertSame('report_busy', $e->getMessage()); }
        $lease->release();
        $this->assertFalse($lease->isActive());
        $next = $service->beginExecution();
        $this->assertTrue($next->isActive());
        $next->release();
    }

    public function test_failed_refresh_returns_no_lease_and_releases_lock(): void
    {
        try { $this->fake(new RuntimeException('database_measurement'))->beginExecution(); $this->fail('Expected failure'); }
        catch (RuntimeException $e) { $this->assertSame('database_measurement', $e->getMessage()); }
        $next = $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->beginExecution();
        $this->assertTrue($next->isActive());
        $next->release();
    }

    public function test_atomic_report_adds_external_databases_and_correction_without_sqlite_double_count(): void
    {
        $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->refresh();
        $report = json_decode(file_get_contents($this->path), true);
        $this->assertSame(650, $report['used_bytes']);
        $this->assertSame(50, $report['correction_bytes']);
        $this->assertSame(['db_a', 'db_b'], $report['databases']);
        $this->assertSame(0600, fileperms($this->path) & 0777);
        $this->assertSame('valid', app(FinancialAutomationStorageGuard::class)->measurements()['quota_report']['status']);
        $this->assertNull(app(FinancialAutomationStorageGuard::class)->check());
        config()->set('financial_automation.min_quota_free_bytes', 351);
        $this->assertSame('quota_full', app(FinancialAutomationStorageGuard::class)->check());
    }

    public function test_admin_receives_estimate_and_failure_reason(): void
    {
        $admin = \App\Models\User::factory()->create(['is_admin' => true]);
        $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->refresh();
        $this->actingAs($admin)->getJson('/api/admin/financial-automation')->assertOk()
            ->assertJsonPath('resources.quota_report.status', 'valid')
            ->assertJsonPath('resources.quota_report.used_bytes', 650)
            ->assertJsonPath('resources.quota_report.correction_bytes', 50)
            ->assertJsonPath('resources.quota_free_bytes', 350)
            ->assertJsonPath('resource_error', null);
        file_put_contents($this->path, json_encode(['status' => 'failed', 'error' => 'database_measurement']));
        $this->getJson('/api/admin/financial-automation')->assertOk()
            ->assertJsonPath('resources.quota_report.status', 'failed')
            ->assertJsonPath('resources.quota_report.error', 'database_measurement')
            ->assertJsonPath('resource_error', 'quota_unknown');
    }

    public function test_missing_expired_future_corrupt_failed_and_legacy_reports_fail_closed(): void
    {
        $guard = app(FinancialAutomationStorageGuard::class);
        $this->assertSame('missing', $guard->measurements()['quota_report']['status']);
        $this->assertSame('quota_unknown', $guard->check());
        $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->refresh();
        $report = json_decode(file_get_contents($this->path), true);
        foreach (['expired' => time() - 61, 'future' => time() + 60] as $status => $time) {
            $report['measured_at'] = $time; file_put_contents($this->path, json_encode($report));
            $this->assertSame($status, $guard->measurements()['quota_report']['status']);
            $this->assertSame('quota_unknown', $guard->check());
        }
        foreach (['{bad', json_encode(['used_bytes' => 1, 'limit_bytes' => 2, 'measured_at' => time()]), json_encode(['status' => 'failed', 'error' => 'database_measurement'])] as $raw) {
            file_put_contents($this->path, $raw);
            $this->assertSame('quota_unknown', $guard->check());
        }
        config()->set('financial_automation.quota_limit_bytes', null);
        $this->assertSame('configuration', $guard->check());
    }

    public function test_failure_and_concurrent_refresh_do_not_publish_a_fresh_report(): void
    {
        $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->refresh();
        foreach (['home_measurement', 'database_measurement', 'measurement_timeout'] as $reason) {
            try { $this->fake(new RuntimeException($reason))->refresh(); $this->fail('Expected failure'); }
            catch (RuntimeException $e) { $this->assertSame($reason, $e->getMessage()); }
            $this->assertSame(['status' => 'failed', 'error' => $reason], json_decode(file_get_contents($this->path), true));
            $this->assertSame('quota_unknown', app(FinancialAutomationStorageGuard::class)->check());
        }
        $handle = fopen($this->path.'.lock', 'c'); flock($handle, LOCK_EX);
        try { $this->fake(['home_bytes' => 1, 'database_bytes' => 0])->refresh(); $this->fail('Expected busy'); }
        catch (RuntimeException $e) { $this->assertSame('report_busy', $e->getMessage()); }
        finally { flock($handle, LOCK_UN); fclose($handle); }
        $this->assertSame('failed', json_decode(file_get_contents($this->path), true)['status']);
    }

    public function test_reader_sees_invalid_report_during_measurement_then_complete_replacement(): void
    {
        $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->refresh();
        $service = new class($this->path) extends FinancialAccountStorageReport {
            public array $during = [];
            public function __construct(private string $path) {}
            protected function runWorker(int $timeout): array {
                $this->during = json_decode(file_get_contents($this->path), true);
                return ['home_bytes' => 700, 'database_bytes' => 100];
            }
        };
        $service->refresh();
        $this->assertSame(['status' => 'measuring'], $service->during);
        $this->assertSame(850, json_decode(file_get_contents($this->path), true)['used_bytes']);
    }

    public function test_second_process_cannot_refresh_while_lock_is_held(): void
    {
        $this->fake(['home_bytes' => 500, 'database_bytes' => 100])->refresh();
        $child = new \Symfony\Component\Process\Process([PHP_BINARY, '-r', '$f=fopen($argv[1], "c"); if (!flock($f, LOCK_EX)) exit(1); echo "locked\n"; flush(); sleep(20);', $this->path.'.lock']);
        $child->start();
        try {
            $output = '';
            for ($i = 0; $i < 100 && ! str_contains($output, 'locked'); $i++) { usleep(20000); $output .= $child->getIncrementalOutput(); }
            $this->assertStringContainsString('locked', $output);
            try { $this->fake(['home_bytes' => 700, 'database_bytes' => 100])->refresh(); $this->fail('Expected busy'); }
            catch (RuntimeException $e) { $this->assertSame('report_busy', $e->getMessage()); }
            $this->assertSame(650, json_decode(file_get_contents($this->path), true)['used_bytes']);
        } finally { $child->stop(1); }
    }

    public function test_system_databases_are_rejected_and_mariadb_queries_use_only_the_explicit_scope(): void
    {
        config()->set('financial_automation.quota_mysql_databases', 'db_a,information_schema');
        try { app(FinancialAccountStorageReport::class)->settings(); $this->fail('Expected configuration failure'); }
        catch (RuntimeException $e) { $this->assertSame('configuration', $e->getMessage()); }
        config()->set('financial_automation.quota_mysql_databases', 'db_b,db_a');
        $connection = \Mockery::mock();
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $connection->shouldReceive('select')->once()->withArgs(fn ($sql, $names) => str_contains($sql, 'information_schema.schemata') && $names === ['db_a', 'db_b'])->andReturn([(object) ['schema_name' => 'db_a'], (object) ['schema_name' => 'db_b']]);
        $connection->shouldReceive('selectOne')->once()->withArgs(fn ($sql, $names) => str_contains($sql, 'information_schema.tables') && $names === ['db_a', 'db_b'])->andReturn((object) ['bytes' => '123', 'unknown_count' => 0]);
        DB::shouldReceive('connection')->once()->with('fixture')->andReturn($connection);
        $service = new class extends FinancialAccountStorageReport { protected function homeUsage(int $timeout): int { return 500; } };
        $this->assertSame(['home_bytes' => 500, 'database_bytes' => 123], $service->measure($service->settings()));
    }

    public function test_home_and_database_measurement_failures_are_classified(): void
    {
        $home = getenv('HOME');
        try {
            putenv('HOME=/nonexistent/finance-storage-fixture');
            $this->expectExceptionMessage('home_measurement');
            app(FinancialAccountStorageReport::class)->measure(app(FinancialAccountStorageReport::class)->settings());
        } finally { if ($home === false) putenv('HOME'); else putenv('HOME='.$home); }
    }

    public function test_inaccessible_mariadb_scope_fails_instead_of_undercounting(): void
    {
        $connection = \Mockery::mock();
        $connection->shouldReceive('getDriverName')->once()->andReturn('mysql');
        $connection->shouldReceive('select')->once()->andReturn([(object) ['schema_name' => 'db_a']]);
        DB::shouldReceive('connection')->once()->with('fixture')->andReturn($connection);
        $service = new class extends FinancialAccountStorageReport { protected function homeUsage(int $timeout): int { return 500; } };
        $this->expectExceptionMessage('database_measurement');
        $service->measure($service->settings());
    }
}
