<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialScreenerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.dart.key', 'test-secret');
        Http::preventStrayRequests();
    }

    private function company(int $number): Company
    {
        return Company::create(['corp_code' => sprintf('%08d', $number), 'stock_code' => sprintf('%06d', $number), 'corp_name' => 'Company '.$number, 'modify_date' => '2025-01-01', 'is_active' => true]);
    }

    private function rows(string $code, string $scope = 'CFS'): array
    {
        $names = ['매출액', '영업이익', '당기순이익(손실)', '자산총계', '자본총계', '부채총계', '유동자산', '유동부채'];
        return array_map(fn ($i) => ['corp_code' => $code, 'bsns_year' => '2025', 'reprt_code' => '11011', 'fs_div' => $scope, 'sj_div' => $i < 3 ? 'IS' : 'BS', 'account_nm' => $names[$i], 'thstrm_amount' => '100', 'frmtrm_amount' => '50', 'currency' => 'KRW', 'rcept_no' => '20260301000001'], array_keys($names));
    }

    public function test_collects_in_batches_and_separates_scopes_without_real_http(): void
    {
        for ($i = 1; $i <= 101; $i++) $this->company($i);
        Http::fake(function ($request) {
            $rows = [];
            foreach (explode(',', $request['corp_code']) as $code) $rows = array_merge($rows, $this->rows($code, 'CFS'), $this->rows($code, 'OFS'));
            return Http::response(['status' => '000', 'list' => $rows]);
        });
        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => count(explode(',', $request['corp_code'])) === 100);
        $this->assertDatabaseCount('financial_snapshots', 202);
        $this->assertDatabaseHas('financial_snapshots', ['year' => 2025, 'scope' => 'CFS', 'roe' => 13333]);
        $this->assertDatabaseHas('financial_snapshots', ['year' => 2025, 'scope' => 'OFS', 'roe' => 13333]);
    }

    public function test_collects_exact_duplicate_profit_rows_and_stores_comma_formatted_amounts(): void
    {
        $company = $this->company(1);
        $make = function (string $scope, string $current, string $previous, string $earlier, string $firstOrder, string $secondOrder) use ($company): array {
            $rows = $this->rows($company->corp_code, $scope);
            foreach ($rows as &$row) $row['rcept_no'] = '20260310002820';
            unset($row);
            $profit = array_replace($rows[2], [
                'stock_code' => '005930', 'fs_nm' => $scope === 'CFS' ? '연결재무제표' : '재무제표', 'sj_nm' => '손익계산서',
                'thstrm_nm' => '제 57 기', 'thstrm_dt' => '2025.01.01 ~ 2025.12.31', 'thstrm_amount' => $current,
                'frmtrm_nm' => '제 56 기', 'frmtrm_dt' => '2024.01.01 ~ 2024.12.31', 'frmtrm_amount' => $previous,
                'bfefrmtrm_nm' => '제 55 기', 'bfefrmtrm_dt' => '2023.01.01 ~ 2023.12.31', 'bfefrmtrm_amount' => $earlier, 'ord' => $firstOrder,
            ]);
            $rows[2] = $profit;
            $rows[] = array_replace($profit, ['ord' => $secondOrder]);
            return $rows;
        };
        Http::fake(['*' => Http::response(['status' => '000', 'list' => array_merge(
            $make('CFS', '45,206,805,000,000', '34,451,351,000,000', '15,487,100,000,000', '29', '61'),
            $make('OFS', '33,686,601,000,000', '23,582,565,000,000', '25,397,099,000,000', '30', '62'),
        )])]);
        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertSuccessful();
        $this->assertDatabaseHas('financial_snapshots', ['company_id' => $company->id, 'scope' => 'CFS', 'profit' => 45206805000000]);
        $this->assertDatabaseHas('financial_snapshots', ['company_id' => $company->id, 'scope' => 'OFS', 'profit' => 33686601000000]);
        $this->assertDatabaseCount('financial_sync_failures', 0);
        $stored = DB::table('financial_snapshots')->where('company_id', $company->id)->where('scope', 'CFS')->first();
        $accounts = json_decode($stored->accounts, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(\App\Services\FinancialInteger::amount('45,206,805,000,000'), $accounts['profit']['current']);
        $this->assertSame(\App\Services\FinancialInteger::amount('34,451,351,000,000'), $accounts['profit']['previous']);
    }

    public function test_limited_or_malformed_response_preserves_existing_data_and_can_resume(): void
    {
        $company = $this->company(1);
        $calls = 0;
        Http::fake(function () use (&$calls, $company) {
            return ++$calls === 1 ? Http::response(['status' => '020']) : Http::response(['status' => '000', 'list' => $this->rows($company->corp_code)]);
        });
        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertFailed();
        $run = DB::table('financial_sync_runs')->first();
        $this->assertSame('interrupted', $run->status);
        $this->assertSame(0, (int) $run->last_company_id);
        $this->artisan('dart:sync-financials', ['--resume' => $run->id])->assertSuccessful();
        $this->assertDatabaseHas('financial_snapshots', ['company_id' => $company->id, 'scope' => 'CFS']);
    }

    public function test_api_filters_korean_won_and_places_null_last(): void
    {
        $one = $this->company(1); $two = $this->company(2); $three = $this->company(3);
        foreach ([[$one, 'KRW', 200, 1200], [$two, 'USD', 500, 900], [$three, 'KRW', null, null]] as [$company, $currency, $amount, $roe]) {
            DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS', 'currency' => $currency, 'accounts' => '{}', 'complete' => true, 'collected_at' => now(), 'revenue' => $amount, 'roe' => $roe]);
        }
        Http::fake();
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&revenue_min=100')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', $one->corp_code)->assertJsonPath('data.0.revenue', '200');
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&sort=roe&direction=desc')->assertOk()->assertJsonPath('data.2.corp_code', $three->corp_code);
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&sort=roe;drop')->assertUnprocessable();
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&roe_min=2&roe_max=1')->assertUnprocessable();
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&roe_min=10.00&per_page=1')->assertOk()->assertJsonPath('pagination.total', 1);
        Http::assertNothingSent();
    }

    public function test_partial_response_does_not_replace_complete_snapshot(): void
    {
        $company = $this->company(1);
        DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS', 'currency' => 'KRW', 'accounts' => '{}', 'complete' => true, 'collected_at' => now(), 'roe' => 123]);
        Http::fake(['*' => Http::response(['status' => '000', 'list' => array_slice($this->rows($company->corp_code), 0, 1)])]);
        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertSuccessful();
        $this->assertDatabaseHas('financial_snapshots', ['company_id' => $company->id, 'scope' => 'CFS', 'roe' => 123]);
        $this->assertDatabaseHas('financial_sync_failures', ['company_id' => $company->id, 'scope' => 'CFS', 'reason' => 'incomplete']);
    }

    public function test_rate_limit_and_empty_coverage(): void
    {
        for ($i = 0; $i < 60; $i++) $this->getJson('/api/financial-screener?year=2025&scope=OFS')->assertOk()->assertJsonPath('coverage.count', 0);
        $this->getJson('/api/financial-screener?year=2025&scope=OFS')->assertStatus(429);
    }

    public function test_invalid_response_does_not_advance_or_overwrite_a_snapshot(): void
    {
        $company = $this->company(1);
        DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS', 'currency' => 'KRW', 'accounts' => '{}', 'complete' => true, 'collected_at' => now(), 'roe' => 321]);
        $rows = $this->rows($company->corp_code); $rows[0]['corp_code'] = '99999999';
        Http::fake(['*' => Http::response(['status' => '000', 'list' => $rows])]);
        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertFailed();
        $this->assertDatabaseHas('financial_sync_runs', ['status' => 'interrupted', 'last_company_id' => 0, 'error_code' => 'invalid_response']);
        $this->assertDatabaseHas('financial_snapshots', ['company_id' => $company->id, 'scope' => 'CFS', 'roe' => 321]);
    }

    public function test_pagination_and_deterministic_ties(): void
    {
        $one = $this->company(1); $two = $this->company(2);
        foreach ([$two, $one] as $company) DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS', 'currency' => 'KRW', 'accounts' => '{}', 'complete' => true, 'collected_at' => now(), 'roe' => 100]);
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&sort=roe&direction=desc&per_page=1&page=1')->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.corp_code', $one->corp_code);
        $this->getJson('/api/financial-screener?year=2025&scope=CFS&sort=roe&direction=desc&per_page=1&page=2')->assertOk()->assertJsonPath('data.0.corp_code', $two->corp_code);
    }

    public function test_duplicate_runs_are_blocked_before_any_request(): void
    {
        Http::fake();
        $lock = fopen(storage_path('framework/cache/dart-financial-screener.lock'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try { $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertFailed(); }
        finally { flock($lock, LOCK_UN); fclose($lock); }
        Http::assertNothingSent();
    }

    public function test_year_mismatch_skips_only_affected_company(): void
    {
        $bad = $this->company(1);
        $good = $this->company(2);

        $rows = $this->rows($bad->corp_code);
        $rows[0]['bsns_year'] = '2024';

        Http::fake(['*' => Http::response([
            'status' => '000',
            'list' => array_merge(
                $rows,
                $this->rows($bad->corp_code, 'OFS'),
                $this->rows($good->corp_code),
                $this->rows($good->corp_code, 'OFS')
            ),
        ])]);

        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertSuccessful();
        $this->assertDatabaseMissing('financial_snapshots', ['company_id' => $bad->id]);
        $this->assertDatabaseCount('financial_snapshots', 2);
        $this->assertDatabaseCount('financial_sync_failures', 2);
        $this->assertDatabaseHas('financial_sync_failures', ['company_id' => $bad->id, 'reason' => 'year_mismatch']);
        $this->assertDatabaseHas('financial_sync_runs', ['status' => 'completed', 'processed' => 2, 'success' => 2, 'failed' => 2]);
    }
}
