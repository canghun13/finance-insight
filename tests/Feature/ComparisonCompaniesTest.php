<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ComparisonCompaniesTest extends TestCase
{
    use RefreshDatabase;

    public function test_selection_uses_active_companies_and_validates_codes(): void
    {
        Http::preventStrayRequests();
        Company::create(['corp_code' => '00126380', 'corp_name' => 'Active', 'stock_code' => '005930', 'modify_date' => '2025-01-01', 'is_active' => true]);
        Company::create(['corp_code' => '00164779', 'corp_name' => 'Inactive', 'stock_code' => '000660', 'modify_date' => '2025-01-01', 'is_active' => false]);
        $this->getJson('/api/companies/compare-selection?codes=00164779,00126380,00126380')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00126380');
        $this->getJson('/api/companies/compare-selection?codes=00126380,invalid')->assertUnprocessable();
        $this->getJson('/api/companies/compare-selection?codes=00126380,00164779,00000001,00000002')->assertUnprocessable();
        Http::assertNothingSent();
    }
}
