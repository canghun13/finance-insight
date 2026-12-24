<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class EmailVerificationPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_verification_mail_is_branded(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $user->email_verification_nonce = 'test-nonce'; $user->save();
        $mail = (new VerifyEmail())->toMail($user);
        $this->assertSame('[Finance Insight] 이메일 인증 안내', $mail->subject);
    }

    public function test_registration_requires_verification_but_existing_users_do_not(): void
    {
        Notification::fake();
        $existing = User::factory()->create(['email_verified_at' => null]);
        $this->assertFalse($existing->fresh()->email_verification_required);
        $this->postJson('/api/register', ['name' => 'New user', 'email' => 'new@example.test', 'password' => 'SecurePassword123', 'password_confirmation' => 'SecurePassword123'])->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'new@example.test', 'email_verification_required' => true, 'email_verified_at' => null]);
        Notification::assertSentTo(User::where('email', 'new@example.test')->firstOrFail(), VerifyEmail::class);
    }

    public function test_signed_link_verifies_and_pending_member_cannot_use_protected_api(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $user->email_verification_required = true;
        $user->email_verification_nonce = 'test-nonce';
        $user->save();
        $this->actingAs($user)->getJson('/api/watchlist')->assertForbidden();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(20), ['id' => $user->id, 'hash' => sha1($user->email), 'nonce' => 'test-nonce']);
        $this->get($url.'&extra=1')->assertForbidden();
        $this->get($url)->assertRedirect();
        $this->get($url)->assertForbidden();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->actingAs($user->fresh());
        $this->getJson('/api/watchlist')->assertOk();
    }

    public function test_expired_link_and_changed_email_are_rejected(): void
    {
        $user = User::factory()->create(['email_verified_at' => null]);
        $user->email_verification_nonce = 'test-nonce'; $user->save();
        $url = URL::temporarySignedRoute('verification.verify', now()->subMinute(), ['id' => $user->id, 'hash' => sha1($user->email), 'nonce' => 'test-nonce']);
        $this->get($url)->assertForbidden();
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(20), ['id' => $user->id, 'hash' => sha1($user->email), 'nonce' => 'test-nonce']);
        $user->email = 'other@example.test'; $user->save();
        $this->get($url)->assertForbidden();
    }

    public function test_pending_user_can_request_a_verification_email_with_rate_limit(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => null]);
        $user->email_verification_required = true;
        $user->email_verification_nonce = 'test-nonce';
        $user->save();
        $this->actingAs($user);
        for ($i = 0; $i < 3; $i++) $this->postJson('/api/email/verification-notification')->assertOk();
        $this->postJson('/api/email/verification-notification')->assertStatus(429);
        Notification::assertSentToTimes($user, VerifyEmail::class, 3);
    }

    public function test_email_change_requires_verification_and_deletes_old_reset_token(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $oldEmail = $user->email;
        \DB::table('password_reset_tokens')->insert(['email' => $oldEmail, 'token' => 'test', 'created_at' => now()]);
        $this->actingAs($user)->patchJson('/api/account', ['name' => $user->name, 'email' => 'changed@example.test', 'current_password' => 'OldPassword123'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email_verification_required' => true, 'email_verified_at' => null]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
    }

    public function test_administrator_email_change_requires_verification_and_deletes_old_reset_token(): void
    {
        $admin = User::factory()->create(['password' => 'OldPassword123']);
        $admin->is_admin = true;
        $admin->save();
        $user = User::factory()->create();
        $oldEmail = $user->email;
        \DB::table('password_reset_tokens')->insert(['email' => $oldEmail, 'token' => 'test', 'created_at' => now()]);
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$user->id, ['name' => $user->name, 'email' => 'changed@example.test', 'current_password' => 'OldPassword123'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email_verification_required' => true, 'email_verified_at' => null]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $oldEmail]);
    }
}
