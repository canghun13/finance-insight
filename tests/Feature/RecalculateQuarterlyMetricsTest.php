<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\FinancialInteger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecalculateQuarterlyMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_and_repeated_recalculation_preserve_sources(): void
    {
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $a = []; $ad = []; $qd = [];
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $a[$name] = ['current' => FinancialInteger::amount('1000'), 'previous' => FinancialInteger::amount('800')];
            $ad[$name] = ['statement' => 'IS', 'thstrm_dt' => '2024.07.01 ~ 2025.06.30', 'frmtrm_dt' => '2023.07.01 ~ 2024.06.30'];
            $qd[$name] = ['statement' => 'IS', 'thstrm_dt' => '2024.07.01 ~ 2025.03.31', 'frmtrm_dt' => '2023.07.01 ~ 2024.03.31', 'quarter' => '200', 'cumulative' => '700', 'prior_year_quarter' => '100', 'prior_year_cumulative' => '600'];
        }
        $base = ['company_id' => $company->id, 'year' => 2025, 'scope' => 'CFS', 'currency' => 'KRW', 'complete' => true, 'collected_at' => now()];
        DB::table('financial_snapshots')->insert($base + ['report' => '11011', 'accounts' => json_encode($a), 'period_accounts' => json_encode($ad)]);
        DB::table('financial_snapshots')->insert($base + ['report' => '11014', 'accounts' => '{}', 'period_accounts' => json_encode($qd)]);
        $options = ['--year' => '2025', '--report' => '11014', '--corp-code' => '00000001'];
        $this->artisan('financials:recalculate-quarterly', $options + ['--dry-run' => true])->assertSuccessful();
        $this->assertNull(DB::table('financial_snapshots')->where('report', '11011')->value('period_metrics'));
        $this->artisan('financials:recalculate-quarterly', $options)->assertSuccessful();
        $metrics = DB::table('financial_snapshots')->where('report', '11011')->value('period_metrics');
        $this->assertSame(5000, json_decode($metrics, true)['metrics']['revenue_growth']);
        $this->artisan('financials:recalculate-quarterly', $options)->assertSuccessful();
        $this->assertSame($metrics, DB::table('financial_snapshots')->where('report', '11011')->value('period_metrics'));
        $this->assertSame(json_encode($qd), DB::table('financial_snapshots')->where('report', '11014')->value('period_accounts'));
        $qd['revenue']['cumulative'] = '800';
        DB::table('financial_snapshots')->where('report', '11014')->update(['period_accounts' => json_encode($qd)]);
        $this->artisan('financials:recalculate-quarterly', $options)->assertSuccessful();
        $changed = json_decode(DB::table('financial_snapshots')->where('report', '11011')->value('period_metrics'), true);
        $this->assertSame(FinancialInteger::amount('200'), $changed['amounts']['revenue']['current_scaled_1e30']);
        DB::table('financial_snapshots')->where('report', '11014')->update(['period_accounts' => null]);
        $this->artisan('financials:recalculate-quarterly', $options)->assertSuccessful();
        $this->assertNull(DB::table('financial_snapshots')->where('report', '11011')->value('period_metrics'));
        DB::table('financial_snapshots')->where('report', '11011')->update(['period_metrics' => '{"stale":true}', 'period_accounts' => null]);
        $annualOptions = ['--year' => '2025', '--report' => '11011', '--corp-code' => '00000001'];
        $this->artisan('financials:recalculate-quarterly', $annualOptions)->assertSuccessful();
        $this->assertNull(DB::table('financial_snapshots')->where('report', '11011')->value('period_metrics'));
    }

    public function test_other_process_holding_lock_blocks_both_commands(): void
    {
        if (! function_exists('proc_open')) $this->markTestSkipped('proc_open is unavailable');
        $script = '$f=fopen($argv[1],"c"); if (!flock($f,LOCK_EX|LOCK_NB)) exit(2); echo "locked\n"; flush(); fgets(STDIN); flock($f,LOCK_UN); fclose($f);';
        $process = proc_open([PHP_BINARY, '-r', $script, storage_path('framework/cache/dart-financial-screener.lock')], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        try {
            $this->assertSame("locked\n", fgets($pipes[1]));
            config()->set('services.dart.key', 'fixture');
            $this->artisan('financials:recalculate-quarterly', ['--dry-run' => true])->assertFailed();
            $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--corp-code' => '00000001'])->assertFailed();
        } finally {
            fwrite($pipes[0], "\n"); fclose($pipes[0]);
            fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
        $this->artisan('financials:recalculate-quarterly', ['--dry-run' => true])->assertSuccessful();
    }
}
