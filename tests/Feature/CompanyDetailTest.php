<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\DartReadService;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CompanyDetailTest extends TestCase
{
    use RefreshDatabase;

    private const DETAIL = '/api/companies/00000001';
    private const FINANCIAL = '/api/companies/00000001/financial-statements?year=2024&report=11012&scope=CFS';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.dart.key', 'test-secret');
        Http::preventStrayRequests();
        Company::create(['corp_code' => '00000001', 'corp_name' => 'Test company', 'stock_code' => '00a001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        Company::create(['corp_code' => '00000002', 'corp_name' => 'Inactive', 'stock_code' => '000002', 'modify_date' => '2025-01-01', 'is_active' => false]);
    }

    public function test_company_returns_only_allowed_fields_and_caches_for_24_hours(): void
    {
        Http::fake(fn () => Http::response(['status' => '000', 'corp_name' => 'Test company', 'ceo_nm' => 'CEO', 'bizr_no' => 'private-number'], 200));
        $this->getJson(self::DETAIL)->assertOk()->assertJsonPath('company.stock_code', '00a001')->assertJsonPath('data.ceo_nm', 'CEO')->assertJsonPath('meta.stale', false)->assertJsonMissing(['bizr_no' => 'private-number']);
        $this->getJson(self::DETAIL)->assertOk();
        Http::assertSentCount(1);
        $this->travel(25)->hours();
        $this->getJson(self::DETAIL)->assertOk()->assertJsonPath('meta.stale', false)->assertJsonPath('data.ceo_nm', 'CEO');
        Http::assertSentCount(2);
    }

    public function test_financial_amounts_are_strings_and_missing_values_are_null(): void
    {
        Http::fake(fn () => Http::response(['status' => '000', 'list' => [[
            'sj_div' => 'IS', 'account_id' => 'ifrs-full_Revenue', 'account_nm' => 'Revenue',
            'thstrm_amount' => '9,007,199,254,740,993', 'thstrm_add_amount' => '-12345678901234567890', 'frmtrm_q_amount' => '', 'frmtrm_amount' => '-',
        ]]], 200));
        $this->getJson(self::FINANCIAL)->assertOk()
            ->assertJsonPath('data.0.thstrm_amount', '9,007,199,254,740,993')
            ->assertJsonPath('data.0.thstrm_add_amount', '-12345678901234567890')
            ->assertJsonPath('data.0.frmtrm_q_amount', null)
            ->assertJsonPath('data.0.frmtrm_amount', null)
            ->assertJsonPath('data.0.currency', null)
            ->assertJsonPath('conditions.scope', 'CFS');
        Http::assertSent(fn ($request) => $request['corp_code'] === '00000001' && $request['bsns_year'] === '2024' && $request['reprt_code'] === '11012' && $request['fs_div'] === 'CFS');
    }

    public function test_validation_and_inactive_companies_never_contact_dart(): void
    {
        Http::fake();
        $this->getJson('/api/companies/invalid')->assertUnprocessable();
        $this->getJson('/api/companies/00000002')->assertNotFound();
        $this->getJson('/api/companies/99999999')->assertNotFound();
        $this->getJson('/api/companies/00000001/financial-statements')->assertUnprocessable();
        $this->getJson('/api/companies/00000001/financial-statements?year=2014&report=bad&scope=bad')->assertUnprocessable()->assertJsonValidationErrors(['year', 'report', 'scope']);
        $this->getJson('/api/companies/00000001/financial-statements?year[]=2024&report=11011&scope=CFS')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_no_results_are_cached_for_one_hour_and_conditions_are_separate(): void
    {
        Http::fake(fn () => Http::response(['status' => '013', 'message' => 'not found'], 200));
        $this->getJson(self::FINANCIAL)->assertOk()->assertJsonPath('data', null);
        $this->getJson(self::FINANCIAL)->assertOk();
        $this->getJson(str_replace('scope=CFS', 'scope=OFS', self::FINANCIAL))->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.stale', false);
        Http::assertSentCount(2);
        $this->travel(61)->minutes();
        $this->getJson(self::FINANCIAL)->assertOk()->assertJsonPath('data', null)->assertJsonPath('meta.stale', false);
        Http::assertSentCount(3);
    }

    public function test_stale_success_is_used_on_failure_until_seven_days(): void
    {
        Http::fakeSequence()->push(['status' => '000', 'corp_name' => 'Test company'], 200)->push(['status' => '020', 'message' => 'test-secret'], 200)->push(['status' => '020'], 200);
        $this->getJson(self::DETAIL)->assertOk()->assertJsonPath('meta.stale', false);
        $this->travel(25)->hours();
        $this->getJson(self::DETAIL)->assertOk()->assertJsonPath('meta.stale', true)->assertDontSee('test-secret');
        $this->travel(7)->days();
        $this->getJson(self::DETAIL)->assertStatus(503)->assertJsonPath('error.code', 'upstream_limit')->assertDontSee('test-secret');
    }

    public function test_busy_lock_returns_stale_or_503_without_an_external_call(): void
    {
        Http::fake(fn () => Http::response(['status' => '000', 'corp_name' => 'Test company'], 200));
        $lock = Cache::lock('dart-read:v1:company:00000001:lock', 20);
        $this->assertTrue($lock->get());
        try { $this->getJson(self::DETAIL)->assertStatus(503)->assertJsonPath('error.code', 'busy'); } finally { $lock->release(); }
        Http::assertNothingSent();
        $this->getJson(self::DETAIL)->assertOk();
        $this->travel(25)->hours();
        $this->assertTrue($lock->get());
        try { $this->getJson(self::DETAIL)->assertOk()->assertJsonPath('meta.stale', true); } finally { $lock->release(); }
        Http::assertSentCount(1);
    }

    public function test_upstream_errors_are_safe_and_not_cached(): void
    {
        Http::fakeSequence()->push(['status' => '010', 'message' => 'test-secret'], 200)->push(['status' => '000', 'corp_name' => 'Test company'], 200);
        $this->getJson(self::DETAIL)->assertStatus(503)->assertJsonPath('error.code', 'configuration')->assertDontSee('test-secret');
        $this->getJson(self::DETAIL)->assertOk();
        Http::assertSentCount(2);
    }

    public function test_upstream_statuses_are_mapped_without_caching_failures(): void
    {
        Http::fakeSequence()->push(['status' => '100'], 200)->push(['status' => '800'], 200)->push(['status' => '020'], 200)->push([], 429)->push(['status' => '000', 'corp_name' => 'Test company'], 200);
        $this->getJson(self::DETAIL)->assertStatus(502)->assertJsonPath('error.code', 'upstream_request');
        $this->getJson(self::DETAIL)->assertStatus(503)->assertJsonPath('error.code', 'upstream_unavailable');
        $this->getJson(self::DETAIL)->assertStatus(503)->assertJsonPath('error.code', 'upstream_limit');
        $this->getJson(self::DETAIL)->assertStatus(503)->assertJsonPath('error.code', 'upstream_limit');
        $this->getJson(self::DETAIL)->assertOk();
        Http::assertSentCount(5);
    }

    public function test_invalid_and_oversized_responses_and_timeouts_are_rejected(): void
    {
        Http::fakeSequence()->push('not-json', 200)->push(str_repeat('x', 262145), 200);
        $this->getJson(self::DETAIL)->assertStatus(502)->assertJsonPath('error.code', 'invalid_response');
        $this->getJson(self::DETAIL)->assertStatus(502)->assertJsonPath('error.code', 'response_too_large');
    }

    public function test_connection_failure_is_safe(): void
    {
        Http::fake(fn () => throw new ConnectionException('test-secret'));
        $this->getJson(self::DETAIL)->assertStatus(504)->assertDontSee('test-secret');
    }

    public function test_cache_is_bounded_and_prunes_only_its_own_expired_entries(): void
    {
        Http::fake(fn () => Http::response(['status' => '000', 'corp_name' => 'Test company'], 200));
        Cache::put('unrelated-entry', 'keep', 10 * 86400);
        $service = app(DartReadService::class);
        for ($i = 1; $i <= 81; $i++) {
            $service->company(sprintf('%08d', $i));
        }
        $this->assertCount(80, Cache::get('dart-read:v1:index'));
        $service->company('00000081');
        Http::assertSentCount(82);
        $this->travel(7)->days();
        $this->travel(1)->seconds();
        $service->company('00000081');
        $this->assertCount(1, Cache::get('dart-read:v1:index'));
        $this->assertSame('keep', Cache::get('unrelated-entry'));
        Http::assertSentCount(83);
    }

    public function test_independent_non_seekable_response_streams_are_consumed_once_per_request(): void
    {
        $created = 0;
        Http::fake(function () use (&$created) {
            $created++;
            $stream = new NoSeekStream(Utils::streamFor('{"status":"000","corp_name":"Test company"}'));
            $this->assertFalse($stream->isSeekable());

            return Http::response($stream, 200);
        });

        $service = app(DartReadService::class);
        $this->assertSame('Test company', $service->company('00000001')['data']['corp_name']);
        $this->assertSame('Test company', $service->company('00000003')['data']['corp_name']);
        $this->assertSame(2, $created);
        Http::assertSentCount(2);
    }
}
