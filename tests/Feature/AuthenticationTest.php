<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private function registration(array $overrides = []): array
    {
        return array_merge(['name' => 'Investor', 'email' => ' Investor@Example.com ', 'password' => 'SecurePassword123', 'password_confirmation' => 'SecurePassword123'], $overrides);
    }

    public function test_registration_normalizes_email_hashes_password_and_logs_in(): void
    {
        $response = $this->postJson('/api/register', $this->registration());
        $response->assertCreated()->assertJsonPath('user.email', 'investor@example.com')->assertJsonMissingPath('user.password')->assertJsonMissingPath('user.remember_token')->assertHeader('Cache-Control', 'no-store, private');
        $user = User::where('email', 'investor@example.com')->firstOrFail();
        $this->assertTrue(Hash::check('SecurePassword123', $user->password));
        $this->assertAuthenticatedAs($user);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonMissingPath('user.password');
    }

    public function test_registration_validates_input_and_normalized_duplicate_email(): void
    {
        User::factory()->create(['email' => 'investor@example.com']);
        $this->postJson('/api/register', $this->registration())->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/register', $this->registration(['name' => '', 'email' => 'bad', 'password' => 'short', 'password_confirmation' => 'other']))->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password']);
        $this->postJson('/api/register', $this->registration(['email' => 'new@example.com', 'password' => str_repeat('Aa1', 25), 'password_confirmation' => str_repeat('Aa1', 25)]))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertDatabaseCount('users', 1);
    }

    public function test_login_failure_is_generic_and_success_rotates_session_and_token(): void
    {
        $user = User::factory()->create(['email' => 'investor@example.com', 'password' => 'SecurePassword123']);
        $wrong = $this->postJson('/api/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnprocessable();
        $unknown = $this->postJson('/api/login', ['email' => 'unknown@example.com', 'password' => 'wrong'])->assertUnprocessable();
        $this->assertSame($wrong->json('errors.email'), $unknown->json('errors.email'));
        $this->getJson('/api/me')->assertUnauthorized();
        $oldId = session()->getId();
        $oldToken = session()->token();
        $response = $this->postJson('/api/login', ['email' => ' INVESTOR@example.com ', 'password' => 'SecurePassword123'])->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($oldId, session()->getId());
        $this->assertNotSame($oldToken, $response->json('csrf_token'));
        $this->assertSame(session()->token(), $response->json('csrf_token'));
    }

    public function test_registration_rotates_session_and_csrf_token(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $oldId = session()->getId();
        $oldToken = session()->token();
        $response = $this->postJson('/api/register', $this->registration())->assertCreated();
        $this->assertNotSame($oldId, session()->getId());
        $this->assertNotSame($oldToken, $response->json('csrf_token'));
    }

    public function test_logout_invalidates_authentication_and_rotates_csrf_token(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/me')->assertOk();
        $oldToken = session()->token();
        $this->postJson('/api/logout')->assertOk()->assertJsonStructure(['csrf_token'])->assertJsonMissingPath('user');
        $this->assertNotSame($oldToken, session()->token());
        $this->assertGuest();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/logout')->assertUnauthorized();
    }

    public function test_guest_can_still_access_public_company_search(): void
    {
        $this->getJson('/api/me')->assertUnauthorized();
        $this->getJson('/api/companies/search?q=example')->assertOk();
    }

    public function test_session_endpoint_returns_guest_without_weakening_protected_me(): void
    {
        $this->getJson('/api/session')->assertOk()->assertJsonPath('user', null)
            ->assertJsonStructure(['csrf_token'])->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/me')->assertUnauthorized();

        $user = User::factory()->create();
        $this->actingAs($user)->getJson('/api/session')->assertOk()->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('user.password');
        $user->is_suspended = true;
        $user->save();
        $this->getJson('/api/session')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_login_limits_normalized_account_across_ips(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])->postJson('/api/login', ['email' => ' USER@Example.com ', 'password' => 'bad'])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.6'])->postJson('/api/login', ['email' => 'user@example.com', 'password' => 'bad'])->assertStatus(429);
    }

    public function test_registration_is_rate_limited_by_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/register', [])->assertUnprocessable();
        }
        $this->postJson('/api/register', [])->assertStatus(429);
    }

    public function test_login_is_also_limited_by_ip_for_different_accounts(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/login', ['email' => "user{$i}@example.com", 'password' => 'bad'])->assertUnprocessable();
        }
        $this->postJson('/api/login', ['email' => 'another@example.com', 'password' => 'bad'])->assertStatus(429);
    }
}
