<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\QuarterlyMetrics;
use App\Services\QuarterlyScreenerIndex;
use App\Services\FinancialSortKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QuarterlyScreenerIndexTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot(string $code, string $value, string $scope = 'CFS'): int
    {
        $company = Company::create(['corp_code' => $code, 'corp_name' => $code, 'stock_code' => substr($code, 2), 'modify_date' => '2025-01-01', 'is_active' => true]);
        $accounts = ['revenue' => ['statement' => 'IS', 'thstrm_dt' => '2025.01.01 ~ 2025.03.31', 'frmtrm_dt' => '2024.01.01 ~ 2024.03.31',
            'quarter' => $value, 'cumulative' => '1234', 'prior_year_quarter' => '100', 'prior_year_cumulative' => '200']];
        $metrics = (new QuarterlyMetrics)->calculate($accounts, 'KRW', '11013');
        return DB::table('financial_snapshots')->insertGetId(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'scope' => $scope,
            'currency' => 'KRW', 'accounts' => '{}', 'period_accounts' => json_encode($accounts), 'period_metrics' => json_encode(['version' => 2, 'source' => 'dart', 'metrics' => $metrics]),
            'complete' => true, 'collected_at' => now()]);
    }

    public function test_index_orders_exact_amounts_and_rebuild_is_idempotent(): void
    {
        Http::preventStrayRequests();
        $ids = [$this->snapshot('00000001', '9007199254740993'), $this->snapshot('00000002', '-1000000000000000000000'), $this->snapshot('00000003', '0'), $this->snapshot('00000004', '-0.01', 'OFS')];
        $this->artisan('financials:rebuild-quarterly-screener', ['--year' => '2025', '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseCount('quarterly_screener_values', 0);
        $this->artisan('financials:rebuild-quarterly-screener', ['--year' => '2025'])->assertSuccessful();
        $this->artisan('financials:rebuild-quarterly-screener', ['--year' => '2025'])->assertSuccessful();
        $this->assertDatabaseCount('quarterly_screener_values', 8);
        $ordered = DB::table('quarterly_screener_values')->where('scope', 'CFS')->where('basis', 'quarter')->orderBy('revenue_sort')->pluck('revenue_value')->all();
        $this->assertSame(['-1000000000000000000000', '0', '9007199254740993'], $ordered);
        $filtered = DB::table('quarterly_screener_values')->where('scope', 'CFS')->where('basis', 'quarter')
            ->where('revenue_sort', '>=', FinancialSortKey::fromAmount('0'))->orderBy('revenue_sort')->pluck('revenue_value')->all();
        $this->assertSame(['0', '9007199254740993'], $filtered);
        $this->assertDatabaseHas('quarterly_screener_values', ['snapshot_id' => $ids[0], 'basis' => 'cumulative', 'revenue_value' => '1234']);
        $this->assertDatabaseHas('quarterly_screener_values', ['snapshot_id' => $ids[3], 'basis' => 'quarter', 'scope' => 'OFS', 'revenue_value' => '-0.01']);
        $this->assertDatabaseHas('quarterly_screener_values', ['snapshot_id' => $ids[0], 'basis' => 'quarter', 'operating_value' => null]);
        DB::table('financial_snapshots')->where('id', $ids[0])->delete();
        $this->assertDatabaseMissing('quarterly_screener_values', ['snapshot_id' => $ids[0]]);
        Http::assertNothingSent();
    }

    public function test_invalid_period_removes_sortable_values_without_replacing_null_with_zero(): void
    {
        $id = $this->snapshot('00000001', '99');
        $row = DB::table('financial_snapshots')->where('id', $id)->first();
        DB::transaction(fn () => (new QuarterlyScreenerIndex)->update($row->company_id, $row->year, $row->scope, $row->report));
        $this->assertDatabaseHas('quarterly_screener_values', ['snapshot_id' => $id, 'basis' => 'quarter', 'revenue_value' => '99']);
        $accounts = json_decode($row->period_accounts, true);
        $accounts['revenue']['thstrm_dt'] = 'unknown';
        DB::table('financial_snapshots')->where('id', $id)->update(['period_accounts' => json_encode($accounts)]);
        DB::transaction(fn () => (new QuarterlyScreenerIndex)->update($row->company_id, $row->year, $row->scope, $row->report));
        $this->assertDatabaseHas('quarterly_screener_values', ['snapshot_id' => $id, 'basis' => 'quarter', 'status' => 'period_unverified', 'revenue_value' => null, 'revenue_sort' => null]);
    }

    public function test_sync_and_recalculation_refresh_indexes_including_fourth_quarter(): void
    {
        DB::table('financial_sort_key_state')->where('id', 1)->update(['format_version' => 2]);
        config()->set('services.dart.key', 'fixture');
        Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $names = ['매출액', '영업이익', '당기순이익', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'];
        Http::fake(function ($request) use ($names) {
            $report = $request['reprt_code'];
            $rows = [];
            foreach ($names as $i => $name) {
                $rows[] = ['corp_code' => '00000001', 'bsns_year' => '2025', 'reprt_code' => $report, 'fs_div' => 'CFS', 'sj_div' => $i < 3 ? 'IS' : 'BS', 'account_nm' => $name,
                    'currency' => 'KRW', 'rcept_no' => '20260301000001', 'thstrm_amount' => $report === '11011' ? '1000' : '200',
                    'thstrm_add_amount' => '700', 'frmtrm_amount' => '800', 'frmtrm_add_amount' => '600',
                    'thstrm_dt' => $i < 3 ? ($report === '11011' ? '2025.01.01 ~ 2025.12.31' : '2025.01.01 ~ 2025.09.30') : ($report === '11011' ? '2025.12.31 현재' : '2025.09.30 현재'),
                    'frmtrm_dt' => $i < 3 ? ($report === '11011' ? '2024.01.01 ~ 2024.12.31' : '2024.01.01 ~ 2024.09.30') : '2024.12.31 현재'];
            }
            return Http::response(['status' => '000', 'list' => $rows]);
        });
        foreach (['11011', '11014'] as $report) $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--report' => $report, '--corp-code' => '00000001'])->assertSuccessful();
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 4, 'basis' => 'quarter', 'revenue_value' => '300', 'source' => 'derived_annual_minus_q3']);
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 4, 'basis' => 'quarter', 'revenue_sort' => \App\Services\CompactFinancialSortKey::fromAmount('300')]);
        $this->artisan('financials:recalculate-quarterly', ['--year' => '2025', '--corp-code' => '00000001'])->assertSuccessful();
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 3, 'basis' => 'cumulative', 'revenue_value' => '700']);
        $this->artisan('financials:rebuild-quarterly-screener', ['--year' => '2025'])->assertSuccessful();
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 3, 'basis' => 'cumulative', 'revenue_sort' => \App\Services\CompactFinancialSortKey::fromAmount('700')]);
        DB::table('financial_snapshots')->where('year', 2025)->where('report', '11014')->update(['period_accounts' => null]);
        $this->artisan('financials:recalculate-quarterly', ['--year' => '2025', '--corp-code' => '00000001'])->assertSuccessful();
        $this->assertDatabaseHas('quarterly_screener_values', ['year' => 2025, 'quarter' => 4, 'basis' => 'quarter', 'revenue_value' => null]);
    }
}
