<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

class PasswordRecoveryController extends Controller
{
    public function request(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));
        $user = User::where('email', $email)->where('is_suspended', false)->first();
        if ($user) {
            try { Password::sendResetLink(['email' => $email]); } catch (\Throwable $exception) { /* Avoid exposing account existence or transport details. */ }
        }
        return response()->json(['message' => '계정이 있다면 재설정 메일을 받을 수 있습니다.']);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['bail', 'required', 'string', 'confirmed', PasswordRule::min(12)->letters()->mixedCase()->numbers(), function ($attribute, $value, $fail) { if (strlen($value) > 72) $fail('비밀번호는 72바이트 이하여야 합니다.'); }],
        ]);
        $data['email'] = mb_strtolower(trim($data['email']));
        if (! User::where('email', $data['email'])->where('is_suspended', false)->exists()) return response()->json(['message' => '링크가 올바르지 않거나 만료되었습니다.'], 422);
        $status = DB::transaction(function () use ($data) {
            DB::table('password_reset_tokens')->where('email', $data['email'])->lockForUpdate()->first();
            return Password::reset($data, function (User $user, string $password) {
            if ($user->is_suspended) throw \Illuminate\Validation\ValidationException::withMessages(['email' => '링크가 올바르지 않거나 만료되었습니다.']);
            $user->password = $password;
            $user->session_version++;
            $user->setRememberToken(Str::random(60));
            $user->save();
            event(new \Illuminate\Auth\Events\PasswordReset($user));
            });
        });
        if ($status !== Password::PASSWORD_RESET) return response()->json(['message' => '링크가 올바르지 않거나 만료되었습니다.'], 422);
        return response()->json(['message' => '비밀번호를 변경했습니다. 다시 로그인해 주세요.']);
    }
}
