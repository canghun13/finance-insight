<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WatchlistGroupsTest extends TestCase
{
    use RefreshDatabase;

    public function test_bulk_operations_are_atomic_and_user_scoped(): void
    {
        $first = User::factory()->create(); $other = User::factory()->create();
        foreach (['00000001', '00000002'] as $code) Company::create(['corp_code' => $code, 'corp_name' => $code, 'stock_code' => $code, 'modify_date' => '2025-01-01', 'is_active' => true]);
        $this->actingAs($first)->postJson('/api/watchlist/00000001')->assertCreated();
        $this->actingAs($other)->postJson('/api/watchlist/00000002')->assertCreated();
        $group = $this->postJson('/api/watchlist-groups', ['name' => 'Other'])->json('group.id');
        $this->actingAs($first)->postJson('/api/watchlist/bulk', ['action' => 'move', 'companies' => ['00000001'], 'group_id' => $group])->assertNotFound();
        $this->postJson('/api/watchlist/bulk', ['action' => 'remove', 'companies' => ['00000001', '00000002']])->assertNotFound();
        $this->assertDatabaseCount('watchlists', 2);
        $this->postJson('/api/watchlist/bulk', ['action' => 'remove', 'companies' => ['00000001', '00000001']])->assertUnprocessable();
        $mine = $this->postJson('/api/watchlist-groups', ['name' => 'Mine'])->json('group.id');
        $this->postJson('/api/watchlist/bulk', ['action' => 'move', 'companies' => ['00000001'], 'group_id' => $mine])->assertOk();
        $this->getJson('/api/watchlist')->assertJsonPath('companies.0.group_id', $mine);
        $this->postJson('/api/watchlist/bulk', ['action' => 'remove', 'companies' => ['00000001']])->assertOk();
        $this->assertDatabaseCount('watchlists', 1);
    }

    public function test_group_lifecycle_preserves_companies_and_supports_moves(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Example', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        // Existing entries have no group after the migration.
        DB::table('watchlists')->insert(['user_id' => $user->id, 'company_id' => $company->id]);
        $this->actingAs($user)->getJson('/api/watchlist')->assertJsonPath('companies.0.group_id', null);
        $id = $this->postJson('/api/watchlist-groups', ['name' => ' Growth '])->assertCreated()->assertJsonPath('group.name', 'Growth')->json('group.id');
        $other = $this->postJson('/api/watchlist-groups', ['name' => 'Income'])->assertCreated()->json('group.id');
        $this->getJson('/api/watchlist-groups')->assertJsonCount(2, 'groups');
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => $id])->assertOk();
        $this->getJson('/api/watchlist')->assertJsonPath('companies.0.group_id', $id);
        $this->patchJson('/api/watchlist-groups/'.$id, ['name' => 'Updated'])->assertOk()->assertJsonPath('group.name', 'Updated');
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => $other])->assertOk();
        $this->getJson('/api/watchlist')->assertJsonPath('companies.0.group_id', $other);
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => null])->assertOk();
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => $id])->assertOk();
        $this->deleteJson('/api/watchlist-groups/'.$id)->assertOk();
        $this->assertDatabaseHas('watchlists', ['user_id' => $user->id, 'company_id' => $company->id, 'group_id' => null]);
        $this->getJson('/api/watchlist')->assertJsonCount(1, 'companies')->assertJsonPath('companies.0.group_id', null);
    }

    public function test_validation_duplicate_names_and_user_isolation(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Example', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $this->getJson('/api/watchlist-groups')->assertUnauthorized();
        $this->postJson('/api/watchlist-groups', ['name' => 'A'])->assertUnauthorized();
        $this->actingAs($first)->postJson('/api/watchlist/00000001')->assertCreated();
        $id = $this->postJson('/api/watchlist-groups', ['name' => 'Growth'])->assertCreated()->json('group.id');
        $this->postJson('/api/watchlist-groups', ['name' => ' growth '])->assertUnprocessable();
        $this->postJson('/api/watchlist-groups', ['name' => ' '])->assertUnprocessable();
        $this->postJson('/api/watchlist-groups', ['name' => str_repeat('a', 61)])->assertUnprocessable();
        $secondId = $this->actingAs($second)->postJson('/api/watchlist-groups', ['name' => 'Growth'])->assertCreated()->json('group.id');
        $this->getJson('/api/watchlist-groups')->assertJsonCount(1, 'groups')->assertJsonPath('groups.0.id', $secondId);
        $this->patchJson('/api/watchlist-groups/'.$id, ['name' => 'Other'])->assertNotFound();
        $this->deleteJson('/api/watchlist-groups/'.$id)->assertNotFound();
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => $id])->assertNotFound();
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => $secondId])->assertNotFound();
        $this->assertDatabaseHas('watchlists', ['user_id' => $first->id, 'company_id' => $company->id, 'group_id' => null]);
        $this->actingAs($first)->patchJson('/api/watchlist/00000001/group', [])->assertUnprocessable();
        $this->patchJson('/api/watchlist/00000001/group', ['group_id' => $secondId])->assertNotFound();
        $this->postJson('/api/watchlist-groups', ['name' => 'Income'])->assertCreated();
        $income = DB::table('watchlist_groups')->where('user_id', $first->id)->where('name', 'Income')->value('id');
        $this->patchJson('/api/watchlist-groups/'.$income, ['name' => 'growth'])->assertUnprocessable();
    }
}
