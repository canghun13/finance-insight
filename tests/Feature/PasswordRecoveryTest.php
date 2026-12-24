<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_mail_is_branded_and_preserves_configured_subpath(): void
    {
        config(['app.url' => 'https://example.test/finance-insight-dev']);
        $user = User::factory()->create();
        $mail = (new ResetPassword('test-token'))->toMail($user);
        $this->assertSame('[Finance Insight] 비밀번호 재설정 안내', $mail->subject);
        $this->assertStringStartsWith('https://example.test/finance-insight-dev/?', $mail->actionUrl);
        $html = (string) $mail->render();
        $this->assertStringContainsString('alt="Finance Insight"', $html);
        $this->assertStringContainsString('https://example.test/finance-insight-dev/favicon.svg', $html);
        $this->assertStringNotContainsString('Laravel Logo', $html);
    }

    public function test_request_is_generic_and_does_not_send_to_suspended_users(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $suspended = User::factory()->create(['is_suspended' => true]);
        $expected = $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk()->json('message');
        $this->postJson('/api/forgot-password', ['email' => 'missing@example.test'])->assertOk()->assertJsonPath('message', $expected);
        $this->postJson('/api/forgot-password', ['email' => $suspended->email])->assertOk()->assertJsonPath('message', $expected);
        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertNotSentTo($suspended, ResetPassword::class);
    }

    public function test_reset_invalidates_session_and_token_cannot_be_reused(): void
    {
        $user = User::factory()->create(['password' => 'OldPassword123']);
        $token = Password::broker()->createToken($user);
        $body = ['email' => $user->email, 'token' => $token, 'password' => 'NewPassword123', 'password_confirmation' => 'NewPassword123'];
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'OldPassword123'])->assertOk();
        $this->postJson('/api/reset-password', $body)->assertOk();
        $this->assertSame(1, $user->fresh()->session_version);
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/reset-password', $body)->assertUnprocessable();
    }

    public function test_admin_must_authenticate_and_email_action_is_logged(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['password' => 'OldPassword123']);
        $admin->is_admin = true; $admin->save();
        $user = User::factory()->create();
        $this->actingAs($user)->patchJson('/api/admin/users/'.$user->id.'/password-reset', ['current_password' => 'OldPassword123'])->assertForbidden();
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$user->id.'/password-reset', ['current_password' => 'wrong'])->assertUnprocessable();
        $this->patchJson('/api/admin/users/'.$user->id.'/password-reset', ['current_password' => 'OldPassword123'])->assertOk();
        Notification::assertSentTo($user, ResetPassword::class);
        $this->assertDatabaseHas('admin_activities', ['actor_id' => $admin->id, 'target_id' => $user->id, 'action' => 'password_reset_mail']);
    }
}
