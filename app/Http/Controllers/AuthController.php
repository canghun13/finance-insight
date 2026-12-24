<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $this->normalizeEmail($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::min(12)->letters()->mixedCase()->numbers(), function ($attribute, $value, $fail) {
                if (strlen($value) > 72) {
                    $fail('비밀번호는 72바이트 이하여야 합니다.');
                }
            }],
        ]);

        try {
            $user = DB::transaction(function () use ($data) {
                $user = new User($data);
                $user->email_verification_required = true;
                $user->email_verification_nonce = \Illuminate\Support\Str::random(64);
                $user->save();
                return $user;
            });
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true) && User::where('email', $data['email'])->exists()) {
                throw ValidationException::withMessages(['email' => '이미 사용 중인 이메일입니다.']);
            }
            throw $exception;
        }

        $user->refresh();
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->put('auth_password_hash', $user->getAuthPassword());
        $request->session()->put('auth_session_version', $user->session_version);

        $mailSent = true;
        try { $user->sendEmailVerificationNotification(); } catch (\Throwable $exception) { $mailSent = false; }

        return $this->userResponse($request, 201, $mailSent);
    }

    public function login(Request $request): JsonResponse
    {
        $this->normalizeEmail($request);
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        if (! Auth::attempt($credentials + ['is_suspended' => false])) {
            throw ValidationException::withMessages(['email' => '이메일 또는 비밀번호가 올바르지 않습니다.']);
        }

        $request->session()->regenerate();
        $request->session()->regenerateToken();
        $request->session()->put('auth_password_hash', $request->user()->getAuthPassword());
        $request->session()->put('auth_session_version', $request->user()->session_version);

        return $this->userResponse($request);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['csrf_token' => $request->session()->token()]);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->userResponse($request);
    }

    public function session(Request $request): JsonResponse
    {
        return $request->user()
            ? $this->userResponse($request)
            : response()->json(['user' => null, 'csrf_token' => $request->session()->token()]);
    }

    private function userResponse(Request $request, int $status = 200, ?bool $mailSent = null): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'is_admin' => $user->is_admin, 'verification_pending' => $user->email_verification_required && ! $user->hasVerifiedEmail()],
            'csrf_token' => $request->session()->token(),
            'verification_mail_sent' => $mailSent,
        ], $status);
    }

    private function normalizeEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
    }
}
