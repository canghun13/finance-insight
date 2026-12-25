<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DisclosuresTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 6, 30)->startOfDay());
        config()->set('services.dart.key', 'test-secret');
        Http::preventStrayRequests();
    }

    private function disclosureResponseFixture(): array
    {
        return ['status' => '000', 'page_no' => 2, 'page_count' => 20, 'total_count' => 21, 'total_page' => 2, 'message' => 'test-secret', 'list' => [[
            'corp_cls' => 'Y', 'corp_name' => 'Example', 'corp_code' => '00000001', 'stock_code' => '005930',
            'report_nm' => '[기재정정]사업보고서', 'rcept_no' => '20260630000001', 'flr_nm' => 'Filer', 'rcept_dt' => '20260630', 'rm' => '정', 'secret' => 'test-secret',
        ]]];
    }

    public function test_filters_pagination_and_allowed_fields_are_forwarded_safely(): void
    {
        Http::fake(fn () => Http::response($this->disclosureResponseFixture(), 200));
        $this->getJson('/api/disclosures?corp_code=00000001&start_date=2025-01-01&end_date=2026-06-30&market=Y&type=A&page=2')
            ->assertOk()->assertJsonPath('data.0.report_nm', '[기재정정]사업보고서')->assertJsonPath('data.0.stock_code', '005930')->assertJsonPath('data.0.rm', '정')
            ->assertJsonPath('pagination.page_no', 2)->assertJsonPath('pagination.total_count', 21)->assertDontSee('test-secret');
        Http::assertSent(fn ($r) => $r['corp_code'] === '00000001' && $r['bgn_de'] === '20250101' && $r['end_de'] === '20260630' && $r['corp_cls'] === 'Y' && $r['pblntf_ty'] === 'A' && $r['page_no'] === '2' && $r['page_count'] === '20' && $r['sort'] === 'date' && $r['sort_mth'] === 'desc' && $r['last_reprt_at'] === 'N');
    }

    public function test_default_period_validation_and_unfiltered_three_month_limit(): void
    {
        Http::fake(fn () => Http::response(['status' => '013'], 200));
        $this->getJson('/api/disclosures')->assertOk()->assertJsonPath('conditions.start_date', '2026-06-01')->assertJsonPath('conditions.end_date', '2026-06-30')->assertJsonPath('data', [])->assertJsonPath('pagination.total_count', 0);
        $this->getJson('/api/disclosures?start_date=2026-03-29&end_date=2026-06-30')->assertUnprocessable()->assertJsonValidationErrors('start_date');
        $this->getJson('/api/disclosures?start_date=2026-07-01&end_date=2026-06-30')->assertUnprocessable();
        $this->getJson('/api/disclosures?corp_code=bad&market=X&type=Z&page=0&start_date=2026-02-30')->assertUnprocessable()->assertJsonValidationErrors(['corp_code', 'market', 'type', 'page', 'start_date']);
        $this->getJson('/api/disclosures?corp_code[]=1')->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_success_cache_is_fresh_for_five_minutes_and_stale_on_upstream_failure(): void
    {
        Http::fakeSequence()->push($this->disclosureResponseFixture())->push(['status' => '020', 'message' => 'test-secret']);
        $this->getJson('/api/disclosures')->assertOk()->assertJsonPath('meta.stale', false);
        $this->travel(4)->minutes();
        $this->getJson('/api/disclosures')->assertOk()->assertJsonPath('meta.stale', false);
        Http::assertSentCount(1);
        $this->travel(2)->minutes();
        $this->getJson('/api/disclosures')->assertOk()->assertJsonPath('meta.stale', true)->assertDontSee('test-secret');
        Http::assertSentCount(2);
        $this->assertCount(1, Cache::get('dart-disclosures:v1:index'));
    }

    public function test_empty_cache_expires_after_one_minute_and_pages_have_separate_keys(): void
    {
        Http::fake(fn () => Http::response(['status' => '013'], 200));
        $this->getJson('/api/disclosures')->assertOk();
        $this->getJson('/api/disclosures')->assertOk();
        $this->getJson('/api/disclosures?page=2')->assertOk()->assertJsonPath('pagination.page_no', 2);
        Http::assertSentCount(2);
        $this->travel(61)->seconds();
        $this->getJson('/api/disclosures')->assertOk();
        Http::assertSentCount(3);
    }

    public function test_failure_and_invalid_receipt_are_safe_and_not_cached(): void
    {
        $bad = $this->disclosureResponseFixture(); $bad['list'][0]['rcept_no'] = 'javascript:alert(1)';
        Http::fakeSequence()->push(['status' => '020', 'message' => 'test-secret'])->push($bad)->push($this->disclosureResponseFixture());
        $this->getJson('/api/disclosures')->assertStatus(503)->assertJsonPath('error.code', 'upstream_limit')->assertDontSee('test-secret');
        $this->getJson('/api/disclosures')->assertStatus(502)->assertJsonPath('error.code', 'invalid_response')->assertDontSee('javascript:');
        $this->getJson('/api/disclosures')->assertOk();
        Http::assertSentCount(3);
    }

    public function test_busy_lock_prevents_duplicate_external_requests(): void
    {
        Http::fake();
        $params = ['bgn_de' => '20260601', 'end_de' => '20260630', 'last_reprt_at' => 'N', 'sort' => 'date', 'sort_mth' => 'desc', 'page_no' => '1', 'page_count' => '20'];
        $lock = Cache::lock('dart-disclosures:v1:query:'.hash('sha256', json_encode($params, JSON_THROW_ON_ERROR)).':lock', 45);
        $this->assertTrue($lock->get());
        try {
            $this->getJson('/api/disclosures')->assertStatus(503)->assertJsonPath('error.code', 'busy');
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }
}
