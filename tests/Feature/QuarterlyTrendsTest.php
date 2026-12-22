<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Services\FinancialInteger;
use App\Services\FourthQuarterMetrics;
use App\Services\QuarterlyMetrics;
use App\Services\FinancialSnapshotMapper;
use Tests\TestCase;

class QuarterlyTrendsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_quarters_are_scoped_and_precise_without_external_requests(): void
    {
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $account = ['revenue' => ['statement' => 'IS', 'thstrm_dt' => '2025.01.01 ~ 2025.03.31', 'frmtrm_dt' => '2024.01.01 ~ 2024.03.31', 'quarter' => '9007199254740993', 'prior_year_quarter' => '9007199254740993', 'cumulative' => '9007199254740993']];
        $metrics = (new QuarterlyMetrics)->calculate($account, 'KRW', '11013');
        DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'scope' => 'CFS', 'currency' => 'KRW', 'accounts' => '{}', 'period_accounts' => json_encode($account), 'period_metrics' => json_encode(['source' => 'dart', 'version' => 2, 'metrics' => $metrics]), 'complete' => true, 'collected_at' => now()]);
        $this->getJson('/api/companies/00000001/quarterly-trends?scope=CFS&end_year=2025')->assertOk()
            ->assertJsonPath('data.8.quarter', 1)->assertJsonPath('data.8.amounts.quarter.revenue', '9007199254740993')
            ->assertJsonPath('data.8.ratios_scaled_100.quarter.revenue_growth', '0');
        $this->getJson('/api/companies/00000001/quarterly-trends?scope=OFS&end_year=2025')->assertOk()->assertJsonPath('data.8.status', 'not_collected');
        $this->getJson('/api/companies/00000001/quarterly-trends?scope=BAD')->assertUnprocessable();
        $this->getJson('/api/companies/00000001/quarterly-trends?scope=CFS&end_year=1900')->assertUnprocessable();
    }

    public function test_fourth_quarter_requires_matching_derived_result_and_keeps_scaled_values_exact(): void
    {
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $annual = []; $period = []; $third = [];
        foreach (['revenue', 'operating', 'profit'] as $name) {
            $annual[$name] = ['current' => FinancialInteger::amount('9007199254741993'), 'previous' => FinancialInteger::amount('800')];
            $period[$name] = ['statement' => 'IS', 'thstrm_dt' => '2025.01.01 ~ 2025.12.31', 'frmtrm_dt' => '2024.01.01 ~ 2024.12.31'];
            $third[$name] = ['statement' => 'IS', 'thstrm_dt' => '2025.01.01 ~ 2025.09.30', 'frmtrm_dt' => '2024.01.01 ~ 2024.09.30', 'cumulative' => '1000', 'prior_year_cumulative' => '600'];
        }
        $base = ['company_id' => $company->id, 'year' => 2025, 'scope' => 'CFS', 'currency' => 'KRW', 'complete' => true, 'collected_at' => now()];
        DB::table('financial_snapshots')->insert($base + ['report' => '11011', 'accounts' => json_encode($annual), 'period_accounts' => json_encode($period)]);
        DB::table('financial_snapshots')->insert($base + ['report' => '11014', 'accounts' => '{}', 'period_accounts' => json_encode($third)]);
        $a = DB::table('financial_snapshots')->where('report', '11011')->first();
        $q = DB::table('financial_snapshots')->where('report', '11014')->first();
        DB::table('financial_snapshots')->where('id', $a->id)->update(['period_metrics' => json_encode((new FourthQuarterMetrics)->calculate($a, $q))]);
        $this->getJson('/api/companies/00000001/quarterly-trends?scope=CFS&end_year=2025')->assertOk()
            ->assertJsonPath('data.11.quarter', 4)->assertJsonPath('data.11.amounts.quarter.revenue', '9007199254740993')
            ->assertJsonPath('data.11.amounts.cumulative.revenue', '9007199254741993');
        $third['revenue']['cumulative'] = '1';
        DB::table('financial_snapshots')->where('id', $q->id)->update(['period_accounts' => json_encode($third)]);
        $this->getJson('/api/companies/00000001/quarterly-trends?scope=CFS&end_year=2025')->assertOk()
            ->assertJsonPath('data.11.status', 'calculation_unavailable')->assertJsonPath('data.11.amounts.quarter.revenue', null);
    }

    public function test_future_current_year_periods_are_not_invented_and_old_metric_versions_are_unavailable(): void
    {
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $year = (int) now()->year;
        $accounts = ['revenue' => ['statement' => 'IS', 'thstrm_dt' => $year.'.01.01 ~ '.$year.'.03.31', 'quarter' => '0', 'cumulative' => '0']];
        DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => $year, 'report' => '11013', 'scope' => 'CFS', 'currency' => 'KRW', 'accounts' => '{}', 'period_accounts' => json_encode($accounts), 'period_metrics' => json_encode(['source' => 'dart', 'version' => 1, 'metrics' => ['quarter' => ['revenue_growth' => 0]]]), 'complete' => true, 'collected_at' => now()]);
        $response = $this->getJson('/api/companies/00000001/quarterly-trends?scope=CFS')->assertOk();
        $current = array_values(array_filter($response->json('data'), fn ($item) => $item['year'] === $year));
        $this->assertCount(1, $current);
        $this->assertSame('calculation_unavailable', $current[0]['status']);
        $this->assertSame('0', $current[0]['amounts']['quarter']['revenue']);
    }

    public function test_statuses_are_isolated_by_company_and_scope(): void
    {
        $one = Company::create(['corp_code' => '00000001', 'corp_name' => 'One', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $two = Company::create(['corp_code' => '00000002', 'corp_name' => 'Two', 'stock_code' => '000002', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $year = (int) now()->year - 1;
        $base = ['year' => $year, 'currency' => 'KRW', 'accounts' => '{}', 'collected_at' => now()];
        $missingDate = ['revenue' => ['quarter' => '0', 'cumulative' => null]];
        $dated = ['revenue' => ['thstrm_dt' => $year.'.01.01 ~ '.$year.'.06.30', 'quarter' => '5', 'cumulative' => '8']];
        DB::table('financial_snapshots')->insert($base + ['company_id' => $one->id, 'report' => '11013', 'scope' => 'CFS', 'period_accounts' => json_encode($missingDate), 'complete' => true]);
        DB::table('financial_snapshots')->insert($base + ['company_id' => $one->id, 'report' => '11012', 'scope' => 'CFS', 'period_accounts' => json_encode($dated), 'complete' => false]);
        DB::table('financial_snapshots')->insert($base + ['company_id' => $two->id, 'report' => '11013', 'scope' => 'OFS', 'period_accounts' => json_encode($missingDate), 'complete' => true]);
        $response = $this->getJson("/api/companies/00000001/quarterly-trends?scope=CFS&end_year={$year}")->assertOk();
        $response->assertJsonPath('data.8.status', 'period_unverified')->assertJsonPath('data.8.amounts.quarter.revenue', '0')
            ->assertJsonPath('data.8.amounts.cumulative.revenue', null)->assertJsonPath('data.9.status', 'incomplete')
            ->assertJsonPath('data.10.status', 'not_collected');
        $this->getJson("/api/companies/00000001/quarterly-trends?scope=OFS&end_year={$year}")->assertOk()->assertJsonPath('data.8.status', 'not_collected');
        $this->getJson("/api/companies/00000002/quarterly-trends?scope=OFS&end_year={$year}")->assertOk()->assertJsonPath('data.8.status', 'period_unverified');
        $this->getJson('/api/companies/invalid/quarterly-trends?scope=CFS')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_reported_quarter_and_cumulative_fields_remain_distinct(): void
    {
        foreach (['11013', '11012', '11014'] as $report) {
            $rows = [['sj_div' => 'IS', 'account_nm' => '매출액', 'currency' => 'KRW', 'rcept_no' => '20261115000001',
                'thstrm_amount' => '195253209000000', 'thstrm_add_amount' => '500626123000000',
                'frmtrm_amount' => '86061747000000', 'frmtrm_add_amount' => '250000000000000']];
            $mapped = (new FinancialSnapshotMapper)->map($rows, $report);
            $this->assertTrue($mapped['valid']);
            $revenue = $mapped['period_accounts']['revenue'];
            $this->assertSame('195253209000000', $revenue['quarter']);
            $this->assertSame('500626123000000', $revenue['cumulative']);
            $this->assertSame('86061747000000', $revenue['prior_year_quarter']);
            $this->assertSame('250000000000000', $revenue['prior_year_cumulative']);
        }
    }
}
