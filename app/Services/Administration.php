<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Administration
{
    public static function locked(callable $operation): mixed
    {
        return DB::transaction(function () use ($operation) {
            DB::table('administration_lock')->where('id', 1)->increment('version');
            return $operation();
        }, 5);
    }

    public static function changeRole(string $email, bool $grant): void
    {
        self::locked(function () use ($email, $grant) {
            $user = User::where('email', mb_strtolower(trim($email)))->firstOrFail();
            if ($grant && $user->is_suspended) {
                throw ValidationException::withMessages(['email' => '정지된 회원에게 관리자 권한을 부여할 수 없습니다.']);
            }
            if (! $grant && $user->is_admin && User::where('is_admin', true)->count() <= 1) {
                throw ValidationException::withMessages(['email' => '마지막 관리자의 권한은 회수할 수 없습니다.']);
            }
            if ((bool) $user->is_admin === $grant) return;
            $user->is_admin = $grant;
            $user->save();
            DB::table('admin_activities')->insert(['actor_id' => null, 'target_id' => $user->id, 'action' => $grant ? 'grant_admin' : 'revoke_admin', 'reason' => null, 'created_at' => now()]);
        });
    }
}
