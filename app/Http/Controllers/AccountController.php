<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Administration;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'current_password' => [Rule::requiredIf($request->input('email') !== $user->email), 'nullable', 'string', 'current_password'],
        ]);

        try {
            DB::transaction(function () use ($user, $data) {
                if ($user->email !== $data['email']) {
                    DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                    $user->email_verified_at = null;
                    $user->email_verification_required = true;
                    $user->email_verification_nonce = \Illuminate\Support\Str::random(64);
                }
                $user->name = $data['name'];
                $user->email = $data['email'];
                $user->save();
            });
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true) && User::where('email', $data['email'])->whereKeyNot($user->id)->exists()) {
                throw ValidationException::withMessages(['email' => '이미 사용 중인 이메일입니다.']);
            }
            throw $exception;
        }

        return $this->response($request);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password'],
            'password' => ['bail', 'required', 'string', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers(), function ($attribute, $value, $fail) {
                if (strlen($value) > 72) $fail('비밀번호는 72바이트 이하여야 합니다.');
            }],
        ]);
        $user = $request->user();
        DB::transaction(function () use ($user, $data) {
            $user->password = $data['password'];
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
            $user->save();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        });
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->put('auth_password_hash', $user->getAuthPassword());

        return $this->response($request);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['current_password' => ['required', 'string', 'current_password'], 'confirmation' => ['required', Rule::in(['탈퇴'])]]);
        $user = $request->user();
        Administration::locked(function () use ($user) {
            $user = User::findOrFail($user->id);
            if ($user->is_admin && User::where('is_admin', true)->count() <= 1) {
                throw ValidationException::withMessages(['confirmation' => '마지막 관리자는 탈퇴할 수 없습니다.']);
            }
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            $user->delete();
        });
        // The deleted model must not be saved again while rotating a remember token.
        Auth::guard()->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    private function response(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'is_admin' => $user->is_admin, 'verification_pending' => $user->email_verification_required && ! $user->hasVerifiedEmail()], 'csrf_token' => $request->session()->token()]);
    }
}
