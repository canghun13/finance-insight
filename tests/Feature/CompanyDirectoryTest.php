<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanyDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $code, string $stock, string $name, bool $active = true): void
    {
        Company::create(['corp_code' => $code, 'stock_code' => $stock, 'corp_name' => $name, 'modify_date' => '2025-01-01', 'is_active' => $active]);
    }

    public function test_lists_only_active_companies_with_pagination_and_no_external_requests(): void
    {
        Http::fake();
        for ($i = 1; $i <= 23; $i++) {
            $this->company(sprintf('%08d', $i), sprintf('%06d', $i), sprintf('Company %02d', $i));
        }
        $this->company('00000024', '000024', 'Inactive', false);
        $this->getJson('/api/companies')->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('pagination.total', 23)->assertJsonPath('pagination.per_page', 20)->assertJsonPath('pagination.last_page', 2)->assertJsonPath('data.0.corp_code', '00000001')->assertJsonMissingPath('data.0.id');
        $this->getJson('/api/companies?page=2')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.corp_code', '00000021');
        $this->getJson('/api/companies?page=3')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('pagination.total', 23);
        Http::assertNothingSent();
    }

    public function test_search_uses_name_contains_stock_prefix_and_literal_wildcards(): void
    {
        $this->company('00000001', '005930', '삼성전자');
        $this->company('00000002', '00A001', '100%_!\\ Company');
        $this->company('00000003', '005931', '삼성 비활성', false);
        $this->getJson('/api/companies?'.http_build_query(['q' => ' 전자 ']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.stock_code', '005930');
        $this->getJson('/api/companies?q=0059')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/companies?'.http_build_query(['q' => '%_!\\']))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000002');
        $this->getJson('/api/companies?q=missing')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('pagination.total', 0);
    }

    public function test_sort_and_ties_are_stable_across_pages(): void
    {
        $this->company('00000003', '000001', 'Same');
        $this->company('00000001', '000001', 'Same');
        $this->company('00000002', '000002', 'Other');
        $this->getJson('/api/companies?sort=corp_name&direction=asc')->assertJsonPath('data.*.corp_code', ['00000002', '00000001', '00000003']);
        $this->getJson('/api/companies?sort=corp_name&direction=desc')->assertJsonPath('data.*.corp_code', ['00000001', '00000003', '00000002']);
        $this->getJson('/api/companies?sort=stock_code&direction=desc')->assertJsonPath('data.*.corp_code', ['00000002', '00000001', '00000003']);
        $this->getJson('/api/companies?sort=stock_code&direction=asc&per_page=1&page=2')->assertJsonPath('data.0.corp_code', '00000003');
    }

    public function test_rejects_invalid_parameters(): void
    {
        foreach (['sort=invalid', 'direction=sideways', 'page=0', 'page=100001', 'per_page=101', 'q%5B%5D=x', 'q='.str_repeat('x', 101)] as $query) {
            $this->getJson('/api/companies?'.$query)->assertUnprocessable();
        }
    }

    public function test_rate_limit_is_enforced(): void
    {
        for ($i = 0; $i < 60; $i++) $this->getJson('/api/companies')->assertOk();
        $this->getJson('/api/companies')->assertStatus(429);
        $this->getJson('/api/companies/search?q=example')->assertOk();
    }
}
