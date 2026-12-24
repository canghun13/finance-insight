<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Administration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $user->is_admin = true;
        $user->save();
        return $user;
    }

    public function test_member_edit_role_and_deletion_are_guarded_and_logged(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($other)->patchJson('/api/admin/users/'.$target->id, ['name' => 'Changed', 'email' => 'changed@example.com'])->assertForbidden();
        $this->actingAs($admin);
        $this->patchJson('/api/admin/users/'.$target->id, ['name' => 'Changed', 'email' => $other->email, 'current_password' => 'OldPassword123'])->assertUnprocessable();
        $this->patchJson('/api/admin/users/'.$target->id, ['name' => 'Changed', 'email' => 'changed@example.com', 'current_password' => 'bad'])->assertUnprocessable();
        $this->patchJson('/api/admin/users/'.$target->id, ['name' => 'Changed', 'email' => 'changed@example.com', 'current_password' => 'OldPassword123'])->assertOk();
        $this->patchJson('/api/admin/users/'.$target->id.'/role', ['is_admin' => true, 'current_password' => 'incorrect'])->assertUnprocessable();
        $this->patchJson('/api/admin/users/'.$admin->id.'/role', ['is_admin' => false, 'current_password' => 'OldPassword123'])->assertUnprocessable();
        $this->patchJson('/api/admin/users/'.$target->id.'/role', ['is_admin' => true, 'current_password' => 'OldPassword123'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_admin' => true, 'session_version' => 1]);
        $this->patchJson('/api/admin/users/'.$target->id.'/role', ['is_admin' => false, 'current_password' => 'OldPassword123'])->assertOk();
        $this->deleteJson('/api/admin/users/'.$admin->id, ['current_password' => 'OldPassword123', 'confirmation' => '삭제'])->assertUnprocessable();
        $this->deleteJson('/api/admin/users/'.$target->id, ['current_password' => 'incorrect', 'confirmation' => '삭제'])->assertUnprocessable();
        $this->deleteJson('/api/admin/users/'.$target->id, ['current_password' => 'OldPassword123', 'confirmation' => '삭제'])->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $target->id]);
        foreach (['update_user', 'grant_admin', 'revoke_admin', 'delete_user'] as $action) $this->assertDatabaseHas('admin_activities', ['actor_id' => $admin->id, 'target_id' => $target->id, 'action' => $action]);
    }

    public function test_admin_endpoints_require_authentication_and_permission(): void
    {
        $this->getJson('/api/admin/dashboard')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/admin/users')->assertForbidden();
        $this->getJson('/api/admin/activities')->assertForbidden();
        $this->patchJson('/api/admin/users/1/status', ['suspended' => true, 'reason' => 'test'])->assertForbidden();
    }

    public function test_registration_and_profile_cannot_grant_administrator_permissions(): void
    {
        $this->postJson('/api/register', ['name' => 'User', 'email' => 'user@example.com', 'password' => 'SecurePassword123', 'password_confirmation' => 'SecurePassword123', 'is_admin' => true])->assertCreated()->assertJsonPath('user.is_admin', false);
        $this->patchJson('/api/account', ['name' => 'User', 'email' => 'user@example.com', 'is_admin' => true])->assertOk()->assertJsonPath('user.is_admin', false);
        $this->getJson('/api/admin/dashboard')->assertForbidden();
    }

    public function test_dashboard_search_filters_sort_pagination_and_detail(): void
    {
        $admin = $this->admin();
        $target = User::factory()->create(['name' => 'Find Me', 'email' => 'find@example.com']);
        for ($i = 0; $i < 21; $i++) User::factory()->create();
        $this->actingAs($admin)->getJson('/api/admin/dashboard')->assertOk()->assertJsonPath('total', 23)->assertJsonPath('active', 23)->assertJsonPath('suspended', 0);
        $this->getJson('/api/admin/users?search=find%40example.com')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $target->id);
        $numeric = User::factory()->create(['name' => 'Unique 0', 'email' => 'zero@example.com']);
        $this->getJson('/api/admin/users?search=0')->assertOk()->assertJsonFragment(['id' => $numeric->id])->assertJsonMissing(['id' => $target->id]);
        $this->getJson('/api/admin/users?sort=oldest&page=2')->assertOk()->assertJsonPath('current_page', 2)->assertJsonCount(4, 'data');
        $this->getJson('/api/admin/users/'.$target->id)->assertOk()->assertJsonPath('user.email', $target->email)->assertJsonMissingPath('user.password');
        $this->getJson('/api/admin/users?status=suspended')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/admin/users?sort=invalid')->assertUnprocessable();
    }

    public function test_status_changes_are_logged_and_admins_are_protected(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();
        $target = User::factory()->create(['password' => 'OldPassword123']);
        $this->actingAs($admin);
        foreach ([$admin, $otherAdmin] as $protected) {
            $this->patchJson('/api/admin/users/'.$protected->id.'/status', ['suspended' => true, 'reason' => '사유'])->assertUnprocessable();
        }
        $this->patchJson('/api/admin/users/'.$target->id.'/status', ['suspended' => true, 'reason' => ''])->assertUnprocessable();
        $this->patchJson('/api/admin/users/'.$target->id.'/status', ['suspended' => true, 'reason' => '정지 사유'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_suspended' => true, 'session_version' => 1]);
        $this->getJson('/api/admin/users?status=suspended')->assertJsonPath('total', 1);
        $this->patchJson('/api/admin/users/'.$target->id.'/status', ['suspended' => false, 'reason' => '정지 해제'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $target->id, 'is_suspended' => false, 'session_version' => 2]);
        $this->getJson('/api/admin/activities')->assertOk()->assertJsonPath('total', 2)->assertJsonMissingPath('data.0.password');
        $target->delete();
        $this->assertDatabaseHas('admin_activities', ['actor_id' => $admin->id, 'target_id' => $target->id, 'action' => 'suspend']);
    }

    public function test_suspension_blocks_login_and_old_session_after_restore(): void
    {
        $target = User::factory()->create(['password' => 'OldPassword123']);
        $this->postJson('/api/login', ['email' => $target->email, 'password' => 'OldPassword123'])->assertOk();
        $this->assertSame(0, session('auth_session_version'));
        DB::table('users')->where('id', $target->id)->update(['is_suspended' => true, 'session_version' => 1]);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/login', ['email' => $target->email, 'password' => 'OldPassword123'])->assertUnprocessable();
        DB::table('users')->where('id', $target->id)->update(['is_suspended' => false, 'session_version' => 2]);
        $this->postJson('/api/login', ['email' => $target->email, 'password' => 'OldPassword123'])->assertOk();
        session()->put('auth_session_version', 0);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/watchlist')->assertUnauthorized();
    }

    public function test_roles_are_protected_and_revoke_applies_immediately(): void
    {
        $first = $this->admin();
        $second = $this->admin();
        Administration::changeRole($first->email, false);
        $this->actingAs($first->fresh())->getJson('/api/admin/dashboard')->assertForbidden();
        $this->expectException(ValidationException::class);
        Administration::changeRole($second->email, false);
    }

    public function test_last_administrator_cannot_delete_own_account(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->deleteJson('/api/account', ['current_password' => 'OldPassword123', 'confirmation' => '탈퇴'])->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_artisan_role_commands_record_changes_and_protect_the_last_admin(): void
    {
        $first = $this->admin();
        $second = User::factory()->create();
        $this->artisan('admin:role', ['action' => 'grant', 'email' => $second->email])->assertExitCode(0);
        $this->assertDatabaseHas('users', ['id' => $second->id, 'is_admin' => true]);
        $this->artisan('admin:role', ['action' => 'revoke', 'email' => $first->email])->assertExitCode(0);
        $this->artisan('admin:role', ['action' => 'revoke', 'email' => $second->email])->assertExitCode(1);
        $this->assertDatabaseHas('admin_activities', ['actor_id' => null, 'target_id' => $second->id, 'action' => 'grant_admin']);
    }

    public function test_revoked_admin_session_loses_access_on_the_next_request(): void
    {
        $admin = $this->admin();
        $this->admin();
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'OldPassword123'])->assertOk();
        $this->getJson('/api/admin/dashboard')->assertOk();
        Administration::changeRole($admin->email, false);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/admin/dashboard')->assertForbidden();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.is_admin', false);
    }
}
