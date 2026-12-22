<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\FinancialSortKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class QuarterlyScreenerTest extends TestCase
{
    use RefreshDatabase;

    private function add(int $n, ?string $value, string $basis = 'quarter', string $scope = 'CFS', bool $active = true): void
    {
        $company = Company::create(['corp_code' => sprintf('%08d', $n), 'corp_name' => $n === 1 ? '=회사' : '회사'.$n,
            'stock_code' => sprintf('%06d', $n), 'modify_date' => '2025-01-01', 'is_active' => $active]);
        $id = DB::table('financial_snapshots')->insertGetId(['company_id' => $company->id, 'year' => 2025, 'report' => '11014',
            'scope' => $scope, 'currency' => 'KRW', 'accounts' => '{}', 'complete' => true, 'collected_at' => now()]);
        DB::table('quarterly_screener_values')->insert(['snapshot_id' => $id, 'year' => 2025, 'quarter' => 3, 'scope' => $scope,
            'basis' => $basis, 'currency' => 'KRW', 'status' => 'available', 'source' => 'dart',
            'revenue_value' => $value, 'revenue_sort' => FinancialSortKey::fromAmount($value),
            'roe_value' => '1234', 'roe_sort' => FinancialSortKey::fromScaled('1234')]);
    }

    public function test_filters_sort_and_page_are_exact_and_scoped(): void
    {
        Http::preventStrayRequests();
        $this->add(1, '9007199254740993'); $this->add(2, '-2'); $this->add(3, '0'); $this->add(4, null);
        $this->add(5, '123', 'cumulative'); $this->add(6, '123', 'quarter', 'OFS'); $this->add(7, '123', 'quarter', 'CFS', false);
        $url = '/api/quarterly-screener?year=2025&quarter=3&scope=CFS&basis=quarter';
        $this->getJson($url.'&sort=revenue&direction=asc&per_page=2')->assertOk()
            ->assertJsonPath('pagination.total', 4)->assertJsonPath('data.0.revenue', '-2')->assertJsonPath('data.1.revenue', '0');
        $this->getJson($url.'&revenue_min=9007199254740993')->assertOk()->assertJsonPath('coverage.count', 4)->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.revenue', '9007199254740993');
        $this->getJson($url.'&roe_min=12.34&roe_max=12.34')->assertOk()->assertJsonPath('pagination.total', 4);
        $this->getJson($url.'&basis=cumulative')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson($url.'&quarter=5')->assertUnprocessable();
        $this->getJson($url.'&revenue_min=3&revenue_max=2')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_csv_streams_all_results_with_safe_precise_values(): void
    {
        for ($i = 1; $i <= 25; $i++) $this->add($i, $i === 1 ? '9007199254740993' : (string) $i);
        $response = $this->get('/api/quarterly-screener/export?year=2025&quarter=3&scope=CFS&basis=quarter&sort=revenue&direction=desc&per_page=1')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'9007199254740993", $csv);
        $this->assertStringContainsString("'=회사", $csv);
        $this->assertStringContainsString("'00000001", $csv);
        $this->assertStringContainsString('12.34', $csv);
        $this->assertCount(26, preg_split('/\r\n/', trim(substr($csv, 3))));
    }

    public function test_fourth_quarter_metadata_and_missing_zero_are_returned_without_api_calls(): void
    {
        Http::preventStrayRequests();
        $this->add(1, '0');
        DB::table('quarterly_screener_values')->update(['quarter' => 4, 'source' => 'derived_annual_minus_q3', 'operating_value' => null]);
        $this->getJson('/api/quarterly-screener?year=2025&quarter=4&scope=CFS&basis=quarter')->assertOk()
            ->assertJsonPath('data.0.source', 'derived_annual_minus_q3')->assertJsonPath('data.0.revenue', '0')->assertJsonPath('data.0.operating', null);
        Http::assertNothingSent();
    }
}
