<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WatchlistTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Company $inactive;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Active', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $this->inactive = Company::create(['corp_code' => '00000002', 'corp_name' => 'Inactive', 'stock_code' => '000002', 'modify_date' => '2025-01-01', 'is_active' => false]);
    }

    public function test_guest_cannot_access_watchlist(): void
    {
        $this->getJson('/api/watchlist')->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/watchlist/00000001')->assertUnauthorized();
        $this->deleteJson('/api/watchlist/00000001')->assertUnauthorized();
    }

    public function test_add_list_duplicate_and_remove_without_external_requests(): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/watchlist')->assertOk()->assertExactJson(['companies' => []])->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/watchlist/00000001')->assertCreated()->assertJsonPath('created', true);
        $this->postJson('/api/watchlist/00000001')->assertOk()->assertJsonPath('created', false);
        $this->assertDatabaseCount('watchlists', 1);
        $this->getJson('/api/watchlist')->assertOk()->assertJsonCount(1, 'companies')->assertJsonPath('companies.0.corp_code', '00000001');
        $this->deleteJson('/api/watchlist/00000001')->assertOk();
        $this->deleteJson('/api/watchlist/00000001')->assertOk();
        $this->assertDatabaseCount('watchlists', 0);
        Http::assertNothingSent();
    }

    public function test_users_are_isolated_and_cannot_remove_each_others_entries(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first)->postJson('/api/watchlist/00000001')->assertCreated();
        $this->actingAs($second)->getJson('/api/watchlist')->assertJsonCount(0, 'companies');
        $this->deleteJson('/api/watchlist/00000001')->assertOk();
        $this->assertDatabaseHas('watchlists', ['user_id' => $first->id, 'company_id' => $this->company->id]);
        $this->postJson('/api/watchlist/00000001')->assertCreated();
        $this->assertDatabaseCount('watchlists', 2);
    }

    public function test_missing_and_inactive_companies_and_inactive_removal(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->postJson('/api/watchlist/99999999')->assertNotFound();
        $this->deleteJson('/api/watchlist/99999999')->assertNotFound();
        $this->postJson('/api/watchlist/invalid')->assertNotFound();
        $this->postJson('/api/watchlist/00000002')->assertUnprocessable();
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $this->inactive->id]);
        $this->getJson('/api/watchlist')->assertJsonPath('companies.0.is_active', false);
        $this->deleteJson('/api/watchlist/00000002')->assertOk();
        $this->assertDatabaseCount('watchlists', 0);
    }

    public function test_database_enforces_unique_user_company_pair(): void
    {
        $user = User::factory()->create();
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $this->company->id]);
        $this->expectException(QueryException::class);
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $this->company->id]);
    }

    public function test_deleting_user_or_company_cascades_watchlist(): void
    {
        $user = User::factory()->create();
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $this->company->id]);
        $this->company->delete();
        $this->assertDatabaseCount('watchlists', 0);
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $this->inactive->id]);
        $user->delete();
        $this->assertDatabaseCount('watchlists', 0);
    }
}
