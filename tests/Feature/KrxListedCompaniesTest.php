<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class KrxListedCompaniesTest extends TestCase
{
    use RefreshDatabase;

    public function test_resource_failure_during_updates_rolls_back_listing_changes(): void
    {
        $one = $this->company(1, '005930', true, 'KOSPI');
        $this->fakeMarkets(['stockMkt' => $this->table(['005930']), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])]);
        try {
            app(\App\Services\KrxListedCompanies::class)->sync(false, function () use ($one) {
                if (! Company::find($one->id)->is_krx_listed) throw new \RuntimeException('memory_limit');
            });
            $this->fail('Expected resource failure.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('memory_limit', $exception->getMessage());
            $this->assertDatabaseHas('companies', ['id' => $one->id, 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.krx.minimum_companies', 3);
        config()->set('services.krx.minimum_by_market', ['KOSPI' => 1, 'KOSDAQ' => 1, 'KONEX' => 1]);
        config()->set('services.dart.key', 'test-key');
        Http::preventStrayRequests();
    }

    private function company(int $id, string $code, bool $listed = false, ?string $market = null, bool $active = true): Company
    {
        return Company::create(['corp_code' => sprintf('%08d', $id), 'stock_code' => $code, 'corp_name' => 'Company', 'modify_date' => '2025-01-01', 'is_active' => $active, 'is_krx_listed' => $listed, 'krx_market' => $market]);
    }

    private function table(array $codes): string
    {
        $html = '<html><table><tr><th>회사명</th><th>시장구분</th><th>종목코드</th><th>업종</th></tr>';
        foreach ($codes as $code) $html .= '<tr><td>회사</td><td>__MARKET__</td><td>'.$code.'</td><td>업종</td></tr>';
        return $html.'</table></html>';
    }

    private function fakeMarkets(array $markets): void
    {
        Http::fake(fn ($request) => Http::response($this->marketBody($markets[$request['marketType']] ?? '', $request['marketType']), 200));
    }

    private function marketBody(string $body, string $market): string
    {
        return str_replace('__MARKET__', ['stockMkt' => '유가', 'kosdaqMkt' => '코스닥', 'konexMkt' => '코넥스'][$market], $body);
    }

    public function test_dry_run_and_sync_preserve_codes_and_report_unmatched_without_creating_companies(): void
    {
        $one = $this->company(1, '005930');
        $two = $this->company(2, '0159M0');
        $old = $this->company(3, '123456', true, 'KOSPI');
        DB::table('financial_snapshots')->insert(['company_id' => $old->id, 'year' => 2025, 'report' => '11011', 'scope' => 'CFS', 'accounts' => '{}', 'collected_at' => now()]);
        $this->fakeMarkets(['stockMkt' => $this->table(['005930']), 'kosdaqMkt' => $this->table(['0159M0']), 'konexMkt' => $this->table(['480200'])]);
        $this->artisan('krx:sync-listed', ['--dry-run' => true])->expectsOutputToContain('DART unmatched: 480200')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['id' => $one->id, 'is_krx_listed' => false]);
        $this->assertDatabaseHas('companies', ['id' => $old->id, 'is_krx_listed' => true]);
        $this->artisan('krx:sync-listed')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['id' => $one->id, 'stock_code' => '005930', 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
        $this->assertDatabaseHas('companies', ['id' => $two->id, 'stock_code' => '0159M0', 'is_krx_listed' => true, 'krx_market' => 'KOSDAQ']);
        $this->assertDatabaseHas('companies', ['id' => $old->id, 'is_active' => true, 'is_krx_listed' => false, 'krx_market' => null]);
        $this->assertDatabaseCount('companies', 3);
        $this->assertDatabaseHas('financial_snapshots', ['company_id' => $old->id, 'year' => 2025]);
    }

    public function test_invalid_empty_duplicate_and_reduced_lists_leave_existing_data_untouched(): void
    {
        $one = $this->company(1, '005930', true, 'KOSPI');
        $this->company(2, '005931', true, 'KOSPI');
        $cases = [
            ['stockMkt' => $this->table([]), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])],
            ['stockMkt' => $this->table(['005930']), 'kosdaqMkt' => $this->table(['005930']), 'konexMkt' => $this->table(['000003'])],
            ['stockMkt' => '<html>error</html>', 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])],
            ['stockMkt' => $this->table(['005930']), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])],
            ['stockMkt' => $this->table(['123']), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])],
            ['stockMkt' => str_replace('__MARKET__', '코넥스', $this->table(['005930'])), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])],
            ['stockMkt' => str_replace('__MARKET__', '유가증권', $this->table(['005930'])), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])],
        ];
        $case = [];
        Http::fake(function ($request) use (&$case) { return Http::response($this->marketBody($case[$request['marketType']] ?? '', $request['marketType']), 200); });
        foreach ($cases as $case) {
            $this->artisan('krx:sync-listed')->assertFailed();
            $this->assertDatabaseHas('companies', ['id' => $one->id, 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
            $this->assertDatabaseCount('companies', 2);
        }
    }

    public function test_financial_filter_default_and_resume(): void
    {
        $listed = $this->company(1, '005930', true, 'KOSPI');
        $this->company(2, '123456');
        $this->company(3, '123457', true, 'KOSPI', false);
        Http::fake(fn () => Http::response(['status' => '013']));
        $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--krx-listed' => true])->assertSuccessful();
        Http::assertSent(fn ($request) => $request['corp_code'] === $listed->corp_code);
        $this->assertDatabaseHas('financial_sync_runs', ['krx_listed_only' => true, 'processed' => 1]);
        $this->artisan('dart:sync-financials', ['--year' => ['2025']])->assertSuccessful();
        Http::assertSent(fn ($request) => $request['corp_code'] === '00000001,00000002');
        $id = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'report' => '11011', 'status' => 'interrupted', 'krx_listed_only' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->artisan('dart:sync-financials', ['--resume' => $id, '--krx-listed' => true])->assertFailed();
        $this->artisan('dart:sync-financials', ['--resume' => $id])->assertSuccessful();
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $id, 'processed' => 1, 'krx_listed_only' => true]);
    }

    public function test_duplicate_active_dart_stock_codes_abort_without_changes(): void
    {
        $one = $this->company(1, '005930', true, 'KOSPI');
        $this->company(2, '005930');
        $this->fakeMarkets(['stockMkt' => $this->table(['005930']), 'kosdaqMkt' => $this->table(['000002']), 'konexMkt' => $this->table(['000003'])]);
        $this->artisan('krx:sync-listed')->expectsOutputToContain('Multiple active DART companies')->assertFailed();
        $this->assertDatabaseHas('companies', ['id' => $one->id, 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
    }

    public function test_http_error_does_not_change_companies(): void
    {
        $one = $this->company(1, '005930', true, 'KOSPI');
        Http::fake(fn () => Http::response('error', 503));
        $this->artisan('krx:sync-listed')->assertFailed();
        $this->assertDatabaseHas('companies', ['id' => $one->id, 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
    }

    public function test_actual_kind_excel_html_structure_and_cp949_are_parsed(): void
    {
        $one = $this->company(1, '005930');
        $two = $this->company(2, '0159M0');
        $three = $this->company(3, '480200');
        $data = ['stockMkt' => ['유가', '005930'], 'kosdaqMkt' => ['코스닥', '0159M0'], 'konexMkt' => ['코넥스', '480200']];
        Http::fake(function ($request) use ($data) {
            [$market, $code] = $data[$request['marketType']];
            $html = '<html xmlns="http://www.w3.org/1999/xhtml"><head><meta http-equiv="Content-Type" content="text/html; charset=euc-kr" /><title>상장법인목록(EXCEL)</title></head><body><table cellpadding="0" cellspacing="1" class="bbs_tb" border="1"><tr><th>회사명</th><th>시장구분</th><th>종목코드</th><th>업종</th><th>주요제품</th><th>상장일</th><th>결산월</th><th>대표자명</th><th>홈페이지</th><th>지역</th></tr><tr><td>엠디에스코리아</td><td>  '."\n".$market."\n".'  </td><td style="mso-number-format:\'@\';text-align:center;">'.$code.'</td><td>업종</td><td>제품</td><td>2020-01-01</td><td>12월</td><td>대표</td><td></td><td>서울</td></tr></table></body></html>';
            return Http::response(mb_convert_encoding($html, 'CP949', 'UTF-8'), 200, ['Content-Type' => 'application/vnd.ms-excel; charset=EUC-KR']);
        });
        $this->artisan('krx:sync-listed')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['id' => $one->id, 'krx_market' => 'KOSPI']);
        $this->assertDatabaseHas('companies', ['id' => $two->id, 'stock_code' => '0159M0', 'krx_market' => 'KOSDAQ']);
        $this->assertDatabaseHas('companies', ['id' => $three->id, 'krx_market' => 'KONEX']);
    }
}
