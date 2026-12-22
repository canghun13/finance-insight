<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_cannot_access_or_change_accounts(): void
    {
        $this->getJson('/api/me')->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->patchJson('/api/account', [])->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->putJson('/api/account/password', [])->assertUnauthorized();
        $this->deleteJson('/api/account', [])->assertUnauthorized();
    }

    public function test_profile_updates_only_the_current_user_and_requires_password_for_email_changes(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123', 'email' => 'first@example.com']);
        $other = User::factory()->create(['email' => 'other@example.com']);
        $this->actingAs($user)->getJson('/api/me')->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonMissingPath('user.password');
        $this->patchJson('/api/account', ['id' => $other->id, 'name' => 'Updated', 'email' => $user->email])->assertOk()->assertJsonPath('user.name', 'Updated');
        $this->assertDatabaseHas('users', ['id' => $other->id, 'email' => 'other@example.com', 'name' => $other->name]);
        $this->patchJson('/api/account', ['name' => 'Updated', 'email' => ' SECOND@example.com '])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->patchJson('/api/account', ['name' => 'Updated', 'email' => 'second@example.com', 'current_password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->patchJson('/api/account', ['name' => 'Updated', 'email' => ' SECOND@example.com ', 'current_password' => 'OldPassword123'])->assertOk()->assertJsonPath('user.email', 'second@example.com');
    }

    public function test_profile_rejects_invalid_and_duplicate_input(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        User::factory()->create(['email' => 'taken@example.com']);
        $this->actingAs($user)->patchJson('/api/account', ['name' => '', 'email' => 'invalid', 'current_password' => 'OldPassword123'])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email']);
        $this->patchJson('/api/account', ['name' => 'Valid', 'email' => ' TAKEN@example.com ', 'current_password' => 'OldPassword123'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => $user->email]);
    }

    public function test_account_changes_are_rate_limited_per_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        for ($i = 0; $i < 10; $i++) {
            $this->patchJson('/api/account', [])->assertUnprocessable();
        }
        $this->patchJson('/api/account', [])->assertStatus(429);
    }

    public function test_password_change_validates_current_password_and_policy_and_accepts_new_login(): void
    {
        $user = User::factory()->create(['email' => 'user@example.com', 'password' => 'OldPassword123']);
        $this->actingAs($user);
        $this->putJson('/api/account/password', ['current_password' => 'wrong', 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->putJson('/api/account/password', ['current_password' => 'OldPassword123', 'password' => 'short', 'password_confirmation' => 'different'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/account/password', ['current_password' => 'OldPassword123', 'password' => str_repeat('Aa1', 25), 'password_confirmation' => str_repeat('Aa1', 25)])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/account/password', ['current_password' => 'OldPassword123', 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'])->assertOk()->assertJsonMissingPath('user.password');
        $this->assertTrue(Hash::check('NewPassword123', $user->fresh()->password));
        $this->postJson('/api/logout')->assertOk();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'OldPassword123'])->assertUnprocessable();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'NewPassword123'])->assertOk();
    }

    public function test_old_or_unmarked_sessions_are_rejected_after_password_change(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'OldPassword123'])->assertOk();
        $oldHash = session('auth_password_hash');
        $this->putJson('/api/account/password', ['current_password' => 'OldPassword123', 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'])->assertOk();
        $this->getJson('/api/me')->assertOk();
        session()->put('auth_password_hash', $oldHash);
        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'NewPassword123'])->assertOk();
        session()->forget('auth_password_hash');
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_deletion_requires_confirmation_and_password_and_cleans_only_own_data(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $other = User::factory()->create();
        $company = Company::create(['corp_code' => '00000001', 'corp_name' => 'Test', 'stock_code' => '000001', 'modify_date' => '2025-01-01', 'is_active' => true]);
        foreach ([$user, $other] as $owner) {
            DB::table('watchlists')->insert(['user_id' => $owner->id, 'company_id' => $company->id]);
            DB::table('disclosure_reads')->insert(['user_id' => $owner->id, 'company_id' => $company->id, 'rcept_no' => '20250101000001']);
            DB::table('password_reset_tokens')->insert(['email' => $owner->email, 'token' => 'test']);
        }
        $this->actingAs($user)->deleteJson('/api/account', ['current_password' => 'wrong', 'confirmation' => '탈퇴'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->deleteJson('/api/account', ['current_password' => 'OldPassword123', 'confirmation' => 'no'])->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $oldToken = session()->token();
        $response = $this->deleteJson('/api/account', ['current_password' => 'OldPassword123', 'confirmation' => '탈퇴'])->assertOk()->assertJsonMissingPath('user');
        $this->assertNotSame($oldToken, $response->json('csrf_token'));
        $this->assertGuest();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('watchlists', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('disclosure_reads', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseHas('watchlists', ['user_id' => $other->id]);
        $this->assertDatabaseHas('disclosure_reads', ['user_id' => $other->id]);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $other->email]);
    }
}
