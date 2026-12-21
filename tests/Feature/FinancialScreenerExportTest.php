<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialScreenerExportTest extends TestCase
{
    use RefreshDatabase;

    public function test_export_streams_all_filtered_rows_with_bom_and_safe_values(): void
    {
        Http::preventStrayRequests(); Http::fake();
        for ($i = 1; $i <= 25; $i++) {
            $company = Company::create(['corp_code' => sprintf('%08d', $i), 'stock_code' => sprintf('%06d', $i), 'corp_name' => $i === 1 ? '=한글,"회사"' : '기업 '.$i, 'modify_date' => '2025-01-01', 'is_active' => true]);
            DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS', 'currency' => 'KRW', 'accounts' => '{}', 'complete' => true, 'collected_at' => now(), 'revenue' => 9007199254740993, 'roe' => $i]);
        }
        $response = $this->get('/api/financial-screener/export?year=2025&scope=CFS&roe_min=0.01&sort=roe&direction=desc&per_page=2');
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString("'9007199254740993", $csv);
        $this->assertStringContainsString("'=한글", $csv);
        $this->assertStringContainsString('기업 25', $csv);
        $this->assertStringNotContainsString("'기업 25", $csv);
        $this->assertCount(26, preg_split('/\r\n/', trim(substr($csv, 3))));
        $this->assertLessThan(strpos($csv, "'00000001"), strpos($csv, "'00000025"));
        Http::assertNothingSent();
    }

    public function test_export_validates_inputs_and_rejects_empty_results(): void
    {
        $this->getJson('/api/financial-screener/export?year=2025&scope=BAD')->assertUnprocessable();
        $this->getJson('/api/financial-screener/export?year=2025&scope=CFS')->assertUnprocessable();
    }
}
