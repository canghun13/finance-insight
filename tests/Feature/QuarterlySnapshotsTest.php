<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\FinancialSnapshotMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QuarterlySnapshotsTest extends TestCase
{
    use RefreshDatabase;

    private function rows(string $report, string $scope = 'CFS'): array
    {
        $names = ['매출액', '영업이익', '당기순이익(손실)', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'];
        return array_map(fn ($i) => ['corp_code' => '00000001', 'bsns_year' => '2025', 'reprt_code' => $report, 'fs_div' => $scope,
            'sj_div' => $i < 3 ? 'IS' : 'BS', 'account_nm' => $names[$i], 'thstrm_amount' => '171499470000000',
            'thstrm_add_amount' => '305372914000000', 'frmtrm_amount' => '123456789012345678901.25',
            'frmtrm_add_amount' => '80', 'thstrm_dt' => '2024.07.01 ~ 2025.06.30', 'frmtrm_dt' => '2023.07.01 ~ 2024.06.30',
            'currency' => 'KRW', 'rcept_no' => '20260301000001'], array_keys($names));
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.dart.key', 'fixture');
        Http::preventStrayRequests();
        Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
    }

    public function test_reports_and_scopes_coexist_and_preserve_period_meanings(): void
    {
        Http::fake(fn ($request) => Http::response(['status' => '000', 'list' => array_merge($this->rows($request['reprt_code']), $this->rows($request['reprt_code'], 'OFS'))]));
        foreach (['11011', '11013', '11012', '11014'] as $report) {
            $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--report' => $report])->assertSuccessful();
        }
        $this->assertDatabaseCount('financial_snapshots', 8);
        $this->assertDatabaseHas('financial_sync_runs', ['year' => 2025, 'report' => '11012']);
        $snapshot = DB::table('financial_snapshots')->where('report', '11012')->where('scope', 'CFS')->first();
        $accounts = json_decode($snapshot->period_accounts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('171499470000000', $accounts['revenue']['quarter']);
        $this->assertSame('305372914000000', $accounts['revenue']['cumulative']);
        $this->assertSame('123456789012345678901.25', $accounts['revenue']['prior_year_quarter']);
        $this->assertSame('80', $accounts['revenue']['prior_year_cumulative']);
        $this->assertSame('123456789012345678901.25', $accounts['assets']['previous_year_end']);
        $this->assertSame('2024.07.01 ~ 2025.06.30', $accounts['assets']['thstrm_dt']);
        $this->assertNull($snapshot->roe);
        $this->assertNull($snapshot->revenue);
        $annual = json_decode(DB::table('financial_snapshots')->where('report', '11011')->value('period_accounts'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2024.07.01 ~ 2025.06.30', $annual['revenue']['thstrm_dt']);
    }

    public function test_resume_rejects_other_period_options_and_invalid_report(): void
    {
        $id = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'report' => '11014', 'status' => 'interrupted', 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('dart:sync-financials', ['--resume' => $id, '--report' => '11011'])->assertFailed();
        $this->artisan('dart:sync-financials', ['--report' => 'invalid'])->assertFailed();
        Http::fake(fn ($request) => Http::response(['status' => '000', 'list' => $this->rows($request['reprt_code'])]));
        $this->artisan('dart:sync-financials', ['--resume' => $id])->assertSuccessful();
        Http::assertSent(fn ($request) => $request['reprt_code'] === '11014');
    }

    public function test_mismatch_does_not_write_and_quarterly_missing_and_conflicts_are_safe(): void
    {
        Http::fake(fn () => Http::response(['status' => '000', 'list' => $this->rows('11011')]));
        $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--report' => '11012'])->assertFailed();
        $this->assertDatabaseCount('financial_snapshots', 0);
        $rows = $this->rows('11012');
        $rows[0]['thstrm_add_amount'] = null;
        $mapped = (new FinancialSnapshotMapper)->map($rows, '11012');
        $this->assertFalse($mapped['complete']);
        $this->assertNull($mapped['period_accounts']['revenue']['cumulative']);
        $duplicate = $rows[0];
        $duplicate['thstrm_amount'] = '5';
        $rows[] = $duplicate;
        $this->assertFalse((new FinancialSnapshotMapper)->map($rows, '11012')['valid']);
    }

    public function test_incomplete_response_preserves_complete_snapshot_and_year_mismatch_is_recorded(): void
    {
        $company = Company::where('corp_code', '00000001')->firstOrFail();
        DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11012', 'scope' => 'CFS', 'currency' => 'KRW', 'receipt' => '20260301000001', 'accounts' => '{}', 'period_accounts' => '{"preserved":true}', 'complete' => true, 'collected_at' => now()]);
        $rows = $this->rows('11012');
        $rows[0]['thstrm_add_amount'] = null;
        Http::fake(function () use (&$rows) { return Http::response(['status' => '000', 'list' => $rows]); });
        $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--report' => '11012'])->assertSuccessful();
        $this->assertSame('{"preserved":true}', DB::table('financial_snapshots')->where('report', '11012')->where('scope', 'CFS')->value('period_accounts'));
        $rows = array_map(fn ($row) => array_merge($row, ['bsns_year' => '2024']), $this->rows('11013'));
        $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--report' => '11013'])->assertSuccessful();
        $this->assertDatabaseHas('financial_sync_failures', ['company_id' => $company->id, 'reason' => 'year_mismatch']);
        $this->assertDatabaseMissing('financial_snapshots', ['company_id' => $company->id, 'report' => '11013']);
    }

    public function test_legacy_run_defaults_to_annual_report(): void
    {
        $id = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'status' => 'interrupted', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('11011', DB::table('financial_sync_runs')->where('id', $id)->value('report'));
    }

    public function test_collection_rebuilds_fourth_quarter_for_changed_annual_and_third_quarter_only_in_matching_scope_and_year(): void
    {
        $annualAmount = '1000'; $quarterAmount = '700'; $badPeriod = false;
        Http::fake(function ($request) use (&$annualAmount, &$quarterAmount, &$badPeriod) {
            $report = $request['reprt_code'];
            $rows = $this->rows($report);
            foreach ($rows as &$row) {
                $row['thstrm_amount'] = $report === '11011' ? $annualAmount : '200';
                $row['frmtrm_amount'] = '800';
                $row['thstrm_add_amount'] = $quarterAmount;
                $row['frmtrm_add_amount'] = '600';
                if ($report === '11014') {
                    $row['thstrm_dt'] = $badPeriod ? '2024.07.01 ~ 2025.02.28' : '2024.07.01 ~ 2025.03.31';
                    $row['frmtrm_dt'] = '2023.07.01 ~ 2024.03.31';
                }
            }
            return Http::response(['status' => '000', 'list' => $rows]);
        });
        $company = Company::where('corp_code', '00000001')->firstOrFail();
        foreach ([[2024, 'CFS'], [2025, 'OFS']] as [$year, $scope]) {
            DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => $year, 'report' => '11011', 'scope' => $scope, 'accounts' => '{}', 'period_metrics' => 'untouched', 'collected_at' => now()]);
        }
        $run = fn ($report) => $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--report' => $report, '--corp-code' => '00000001'])->assertSuccessful();
        $read = fn () => json_decode(DB::table('financial_snapshots')->where(['company_id' => $company->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS'])->value('period_metrics'), true);
        $run('11011'); $run('11014');
        $this->assertSame(\App\Services\FinancialInteger::amount('300'), $read()['amounts']['revenue']['current_scaled_1e30']);
        $annualAmount = '1200'; $run('11011');
        $this->assertSame(\App\Services\FinancialInteger::amount('500'), $read()['amounts']['revenue']['current_scaled_1e30']);
        $quarterAmount = '800'; $run('11014');
        $this->assertSame(\App\Services\FinancialInteger::amount('400'), $read()['amounts']['revenue']['current_scaled_1e30']);
        $run('11014');
        $this->assertSame(\App\Services\FinancialInteger::amount('400'), $read()['amounts']['revenue']['current_scaled_1e30']);
        $badPeriod = true; $run('11014');
        $this->assertNull($read()['amounts']['revenue']['current_scaled_1e30']);
        $this->assertSame('untouched', DB::table('financial_snapshots')->where(['company_id' => $company->id, 'year' => 2024, 'scope' => 'CFS'])->value('period_metrics'));
        $this->assertSame('untouched', DB::table('financial_snapshots')->where(['company_id' => $company->id, 'year' => 2025, 'scope' => 'OFS'])->value('period_metrics'));
    }
}
