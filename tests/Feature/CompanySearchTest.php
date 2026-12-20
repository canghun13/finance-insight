<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanySearchTest extends TestCase
{
    use RefreshDatabase;

    private function company(string $corpCode, string $stockCode, string $name, bool $active = true): void
    {
        Company::create(['corp_code' => $corpCode, 'stock_code' => $stockCode, 'corp_name' => $name, 'modify_date' => '2025-01-01', 'is_active' => $active]);
    }

    private function search(array $query): \Illuminate\Testing\TestResponse
    {
        return $this->getJson('/api/companies/search?'.http_build_query($query));
    }

    public function test_name_and_stock_search_preserves_codes_and_omits_inactive_and_extra_fields(): void
    {
        Http::fake();
        $this->company('00000001', '005930', '삼성전자');
        $this->company('00000002', '00a001', '삼성 계열');
        $this->company('00000003', '0000A0', '다른 기업');
        $this->company('00000004', '005931', '삼성 비활성', false);

        $this->search(['q' => ' 삼성전자 '])->assertOk()->assertExactJson(['data' => [['corp_code' => '00000001', 'corp_name' => '삼성전자', 'stock_code' => '005930']]]);
        $this->search(['q' => '전자'])->assertOk()->assertJsonCount(1, 'data');
        $this->search(['q' => '005930'])->assertOk()->assertJsonPath('data.0.stock_code', '005930');
        $this->search(['q' => '0059'])->assertOk()->assertJsonCount(1, 'data');
        $this->search(['q' => '00a001'])->assertOk()->assertJsonPath('data.0.stock_code', '00a001');
        $this->search(['q' => '0000A'])->assertOk()->assertJsonPath('data.0.stock_code', '0000A0');
        $this->search(['q' => '삼성'])->assertOk()->assertJsonCount(2, 'data');
        Http::assertNothingSent();
    }

    public function test_search_priority_and_stable_ties(): void
    {
        $this->company('00000001', 'ABC123', 'Z code exact');
        $this->company('00000002', '000002', 'ABC123');
        $this->company('00000003', 'ABC123', 'A code exact');
        $this->company('00000004', '000004', 'ABC123 prefix');
        $this->company('00000005', '000005', 'contains ABC123');
        // A stock prefix needs a shorter query than a six-character exact code.
        $this->search(['q' => 'ABC123'])->assertOk()->assertJsonPath('data.*.corp_code', ['00000003', '00000001', '00000002', '00000004', '00000005']);

        Company::query()->delete();
        $this->company('00000011', 'AB0001', 'Z prefix');
        $this->company('00000012', '000012', 'AB');
        $this->company('00000013', '000013', 'AB name prefix');
        $this->company('00000014', '000014', 'contains AB');
        $this->search(['q' => 'AB'])->assertOk()->assertJsonPath('data.*.corp_code', ['00000012', '00000011', '00000013', '00000014']);
    }

    public function test_limit_and_input_validation(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->company(sprintf('%08d', $i), sprintf('%06d', $i), 'Company '.sprintf('%02d', $i));
        }
        $this->search(['q' => 'Company'])->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('data.0.corp_name', 'Company 01')->assertJsonPath('data.19.corp_name', 'Company 20');
        $this->search([])->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->search(['q' => '   '])->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->search(['q' => ['invalid']])->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->search(['q' => str_repeat('a', 101)])->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_special_characters_and_like_wildcards_are_literal(): void
    {
        $this->company('00000001', '000001', '100%_!\\ Company');
        $this->company('00000002', '000002', '100ABC Company');
        $this->search(['q' => '%_!\\'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000001');
        $this->search(['q' => '%'])->assertOk()->assertJsonCount(1, 'data');
        $this->search(['q' => '_'])->assertOk()->assertJsonCount(1, 'data');
        $this->search(['q' => "' OR 1=1 --"])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_search_is_rate_limited(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->search(['q' => 'test'])->assertOk();
        }
        $this->search(['q' => 'test'])->assertStatus(429);
    }
}
