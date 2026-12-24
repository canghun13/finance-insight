<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WatchlistDisclosuresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 6, 30)->startOfDay());
        config()->set('services.dart.key', 'private-key');
        Http::preventStrayRequests();
    }

    private function company(string $code): Company
    {
        return Company::create(['corp_code' => $code, 'stock_code' => '005930', 'corp_name' => 'Company '.$code, 'modify_date' => '2025-01-01', 'is_active' => true]);
    }

    private function watch(User $user, Company $company): void
    {
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $company->id]);
    }

    private function item(string $code, string $receipt, string $date = '20260630'): array
    {
        return ['corp_cls' => 'Y', 'corp_name' => 'Company '.$code, 'corp_code' => $code, 'stock_code' => '005930', 'report_nm' => '보고서', 'rcept_no' => $receipt, 'rcept_dt' => $date, 'flr_nm' => '제출인'];
    }

    private function response(array $rows, int $page = 1, int $pages = 1): array
    {
        return ['status' => '000', 'page_no' => $page, 'page_count' => 20, 'total_count' => count($rows), 'total_page' => $pages, 'list' => $rows];
    }

    public function test_guest_and_non_watched_company_are_rejected_and_empty_list_never_calls_dart(): void
    {
        Http::fake();
        $this->getJson('/api/watchlist-disclosures')->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read')->assertUnauthorized();
        $user = User::factory()->create(); $other = User::factory()->create(); $company = $this->company('00000001'); $this->watch($other, $company);
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonPath('meta.watchlist_empty', true)->assertJsonCount(0, 'data');
        $this->getJson('/api/watchlist-disclosures?corp_code=00000001')->assertNotFound();
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_feed_is_scoped_deduplicated_sorted_and_read_state_is_per_user(): void
    {
        $first = User::factory()->create(); $second = User::factory()->create();
        $one = $this->company('00000001'); $two = $this->company('00000002'); $this->watch($first, $one); $this->watch($second, $two);
        $a = $this->item('00000001', '20260630000001'); $b = $this->item('00000002', '20260630000002');
        Http::fake(fn () => Http::response($this->response([$a, $a, $b])));
        $feed = $this->actingAs($first)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000001')->assertJsonPath('data.0.is_new', true)->assertJsonPath('data.0.is_read', false)->assertDontSee('private-key');
        $token = $feed->json('data.0.read_token');
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read', ['token' => $token])->assertOk();
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read', ['token' => $token])->assertOk();
        $this->assertDatabaseCount('disclosure_reads', 1);
        $this->getJson('/api/watchlist-disclosures')->assertJsonPath('data.0.is_read', true)->assertJsonPath('data.0.is_new', false);
        $this->actingAs($second)->getJson('/api/watchlist-disclosures')->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000002')->assertJsonPath('data.0.is_read', false);
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read')->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_grouped_company_remains_in_disclosure_feed(): void
    {
        $user = User::factory()->create();
        $company = $this->company('00000001');
        $this->watch($user, $company);
        $group = DB::table('watchlist_groups')->insertGetId(['user_id' => $user->id, 'name' => 'Group', 'name_key' => 'group']);
        DB::table('watchlists')->where('user_id', $user->id)->update(['group_id' => $group]);
        Http::fake(fn () => Http::response($this->response([$this->item('00000001', '20260630000001')])));
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000001');
    }

    public function test_group_filter_checks_ownership_and_restricts_companies(): void
    {
        $user = User::factory()->create(); $other = User::factory()->create();
        $one = $this->company('00000001'); $two = $this->company('00000002');
        $this->watch($user, $one); $this->watch($user, $two);
        $group = DB::table('watchlist_groups')->insertGetId(['user_id' => $user->id, 'name' => 'A', 'name_key' => 'a']);
        $foreign = DB::table('watchlist_groups')->insertGetId(['user_id' => $other->id, 'name' => 'B', 'name_key' => 'b']);
        DB::table('watchlists')->where('user_id', $user->id)->where('company_id', $one->id)->update(['group_id' => $group]);
        Http::fake(fn () => Http::response($this->response([$this->item('00000001', '20260630000001'), $this->item('00000002', '20260630000002')])));
        $this->actingAs($user)->getJson('/api/watchlist-disclosures?group='.$group)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000001');
        $this->getJson('/api/watchlist-disclosures?group=ungrouped')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.corp_code', '00000002');
        $this->getJson('/api/watchlist-disclosures?group='.$foreign)->assertNotFound();
        $this->getJson('/api/watchlist-disclosures?group='.$group.'&corp_code=00000002')->assertNotFound();
    }

    public function test_type_company_filters_and_pagination_are_applied(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(function ($request) {
            $page = (int) $request['page_no']; $items = [];
            for ($i = 1; $i <= ($page === 1 ? 20 : 2); $i++) $items[] = $this->item('00000001', sprintf('20260630%06d', ($page - 1) * 20 + $i));
            return Http::response($this->response($items, $page, 2));
        });
        $this->actingAs($user)->getJson('/api/watchlist-disclosures?corp_code=00000001&type=A&page=2')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('pagination.total', 22)->assertJsonPath('data.0.rcept_no', '20260630000002');
        Http::assertSent(fn ($request) => $request['pblntf_ty'] === 'A' && $request['corp_code'] === '00000001' && $request['bgn_de'] === '20260601' && $request['sort_mth'] === 'desc');
        $this->getJson('/api/watchlist-disclosures?type=Z&page=0')->assertUnprocessable();
    }

    public function test_two_users_following_same_company_have_independent_read_states(): void
    {
        $first = User::factory()->create(); $second = User::factory()->create(); $company = $this->company('00000001');
        $this->watch($first, $company); $this->watch($second, $company);
        Http::fake(fn () => Http::response($this->response([$this->item('00000001', '20260630000001')])));
        $feed = $this->actingAs($first)->getJson('/api/watchlist-disclosures');
        $token = $feed->json('data.0.read_token');
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read', ['token' => $token])->assertOk();
        $this->getJson('/api/watchlist-disclosures')->assertJsonPath('data.0.is_read', true);
        $this->actingAs($second)->getJson('/api/watchlist-disclosures')->assertJsonPath('data.0.is_read', false)->assertJsonPath('data.0.is_new', true);
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read', ['token' => $token])->assertUnprocessable();
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000002/read', ['token' => $token])->assertUnprocessable();
    }

    public function test_single_company_full_feed_matches_company_filter_and_reuses_cache(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(fn () => Http::response($this->response([$this->item('00000001', '20260630000001')])));
        $all = $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk();
        $one = $this->getJson('/api/watchlist-disclosures?corp_code=00000001')->assertOk();
        $this->assertSame($all->json('data.0.rcept_no'), $one->json('data.0.rcept_no'));
        $this->assertSame($all->json('pagination'), $one->json('pagination'));
        Http::assertSentCount(1);
    }

    public function test_multiple_companies_are_queried_individually_with_bounded_calls(): void
    {
        $user = User::factory()->create();
        for ($i = 1; $i <= 11; $i++) $this->watch($user, $this->company(sprintf('%08d', $i)));
        Http::fake(fn ($request) => Http::response($this->response([$this->item($request['corp_code'], sprintf('20260630%06d', (int) $request['corp_code']))])));
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonPath('meta.truncated', true)->assertJsonCount(10, 'data');
        Http::assertSentCount(10);
    }

    public function test_read_token_cannot_be_used_after_expiration(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(fn () => Http::response($this->response([$this->item('00000001', '20260630000001')])));
        $feed = $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk();
        $this->travel(31)->minutes();
        $this->postJson('/api/watchlist-disclosures/00000001/20260630000001/read', ['token' => $feed->json('data.0.read_token')])->assertUnprocessable();
        $this->assertDatabaseCount('disclosure_reads', 0);
    }

    public function test_new_means_unread_and_within_seven_korean_calendar_days(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(fn () => Http::response($this->response([
            $this->item('00000001', '20260624000001', '20260624'),
            $this->item('00000001', '20260623000001', '20260623'),
        ])));
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonPath('data.0.is_new', true)->assertJsonPath('data.1.is_new', false);
        $this->postJson('/api/watchlist-disclosures/00000001/not-a-receipt/read')->assertNotFound();
    }

    public function test_scan_is_bounded_and_partial_failures_are_visible(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(fn ($request) => Http::response($this->response([$this->item('00000001', sprintf('20260630%06d', (int) $request['page_no']))], (int) $request['page_no'], 100)));
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonPath('meta.truncated', true)->assertJsonPath('meta.scanned_pages', 10);
        Http::assertSentCount(10);
    }

    public function test_upstream_errors_do_not_leak_secrets_and_partial_data_is_not_described_as_complete(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fakeSequence()->push($this->response([$this->item('00000001', '20260630000001')], 1, 2))->push(['status' => '020', 'message' => 'private-key']);
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertOk()->assertJsonPath('meta.partial', true)->assertJsonCount(1, 'data')->assertDontSee('private-key');
    }

    public function test_first_page_failure_returns_safe_error(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(fn () => Http::response(['status' => '020', 'message' => 'private-key']));
        $this->actingAs($user)->getJson('/api/watchlist-disclosures')->assertStatus(503)->assertJsonPath('error.code', 'upstream_limit')->assertDontSee('private-key');
    }

    public function test_rate_limit_bounds_requests_even_when_results_are_cached(): void
    {
        $user = User::factory()->create(); $company = $this->company('00000001'); $this->watch($user, $company);
        Http::fake(fn () => Http::response(['status' => '013']));
        $this->actingAs($user);
        for ($i = 0; $i < 30; $i++) $this->getJson('/api/watchlist-disclosures')->assertOk();
        $this->getJson('/api/watchlist-disclosures')->assertStatus(429);
        Http::assertSentCount(1);
    }
}
