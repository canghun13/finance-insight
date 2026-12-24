<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialTrendsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 6, 1)->startOfDay());
        config()->set('services.dart.key', 'test-secret');
        Http::preventStrayRequests();
        Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
    }

    public function test_annual_years_preserve_missing_negative_and_precision_and_share_cache(): void
    {
        Http::fake(fn ($request) => $request['bsns_year'] === '2025'
            ? Http::response(['status' => '013'], 200)
            : Http::response(['status' => '000', 'list' => [
                ['sj_div' => 'IS', 'account_nm' => 'Operating', 'account_id' => 'dart_OperatingIncomeLoss', 'thstrm_amount' => '-9007199254740993', 'currency' => 'KRW'],
                ['sj_div' => 'BS', 'account_nm' => 'Assets', 'thstrm_amount' => '1'],
            ]], 200));
        $url = '/api/companies/00000001/financial-trends?scope=CFS';
        $this->getJson($url)->assertOk()->assertJsonPath('conditions.report', '11011')
            ->assertJsonPath('data.0.year', 2021)->assertJsonPath('data.4.year', 2025)
            ->assertJsonPath('data.0.data.0.thstrm_amount', '-9007199254740993')->assertJsonCount(1, 'data.0.data')
            ->assertJsonPath('data.4.data', null);
        $this->getJson($url)->assertOk();
        $this->getJson('/api/companies/00000001/financial-statements?year=2021&report=11011&scope=CFS')->assertOk();
        Http::assertSentCount(5);
        Http::assertSent(fn ($request) => $request['reprt_code'] === '11011' && $request['fs_div'] === 'CFS');
    }

    public function test_scope_validation_separation_and_no_automatic_fallback(): void
    {
        Http::fake(fn () => Http::response(['status' => '013'], 200));
        $this->getJson('/api/companies/00000001/financial-trends?scope=bad')->assertUnprocessable();
        $this->getJson('/api/companies/00000001/financial-trends?scope=CFS')->assertOk()->assertJsonPath('data.0.data', null);
        Http::assertSentCount(5);
        Http::assertNotSent(fn ($request) => $request['fs_div'] === 'OFS');
        $this->getJson('/api/companies/00000001/financial-trends?scope=OFS')->assertOk()->assertJsonPath('conditions.scope', 'OFS');
        Http::assertSentCount(10);
    }

    public function test_opt_in_shared_rows_skip_selected_year_and_keep_partial_results_on_limit(): void
    {
        Http::fake(fn ($request) => $request['bsns_year'] === '2022'
            ? Http::response(['status' => '020', 'message' => 'test-secret'], 200)
            : Http::response(['status' => '000', 'list' => [
                ['sj_div' => 'BS', 'account_nm' => 'Assets', 'account_id' => 'ifrs-full_Assets', 'thstrm_amount' => '9007199254740993', 'currency' => 'KRW'],
                ['sj_div' => 'IS', 'account_nm' => 'Revenue', 'thstrm_amount' => '0'],
            ]], 200));
        $this->getJson('/api/companies/00000001/financial-trends?scope=CFS&include_bs=1&exclude_year=2025')
            ->assertOk()->assertJsonPath('data.0.data.0.thstrm_amount', '9007199254740993')
            ->assertJsonPath('data.1.error.code', 'upstream_limit')->assertJsonPath('data.2.error.code', 'skipped')
            ->assertJsonPath('data.3.year', 2024)->assertDontSee('test-secret');
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request['bsns_year'] === '2025');
    }

    public function test_upstream_error_stops_requests_and_is_not_reported_as_missing_data(): void
    {
        Http::fake(fn () => Http::response(['status' => '020', 'message' => 'test-secret'], 200));
        $this->getJson('/api/companies/00000001/financial-trends?scope=CFS')->assertStatus(503)->assertJsonPath('error.code', 'upstream_limit')->assertDontSee('test-secret');
        Http::assertSentCount(1);
    }

    public function test_stale_cached_annual_statements_are_marked_when_dart_fails(): void
    {
        $sequence = Http::fakeSequence();
        for ($i = 0; $i < 5; $i++) {
            $sequence->push(['status' => '000', 'list' => [
                ['sj_div' => 'IS', 'account_nm' => 'Revenue', 'thstrm_amount' => '0'],
            ]], 200);
        }
        for ($i = 0; $i < 5; $i++) {
            $sequence->push(['status' => '020'], 200);
        }
        $url = '/api/companies/00000001/financial-trends?scope=CFS';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.meta.stale', false);
        Http::assertSentCount(5);
        $this->travel(25)->hours();
        $response = $this->getJson($url)->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $response->assertJsonPath("data.$i.meta.stale", true)->assertJsonPath("data.$i.data.0.thstrm_amount", '0');
        }
        Http::assertSentCount(10);
    }
}
