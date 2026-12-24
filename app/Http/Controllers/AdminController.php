<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Administration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminController extends Controller
{
    private function members()
    {
        return User::query()->select(['id', 'name', 'email', 'is_admin', 'is_suspended', 'created_at'])
            ->selectSub(DB::table('watchlists')->selectRaw('count(*)')->whereColumn('watchlists.user_id', 'users.id'), 'watchlist_count');
    }

    public function dashboard()
    {
        return response()->json([
            'total' => User::count(),
            'active' => User::where('is_suspended', false)->count(),
            'suspended' => User::where('is_suspended', true)->count(),
            'recent' => $this->members()->orderByDesc('id')->limit(5)->get(),
        ]);
    }

    public function users(Request $request)
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'name'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = $this->members();
        if (isset($data['search']) && trim($data['search']) !== '') {
            $search = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($data['search']));
            $query->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", ['%'.$search.'%'])->orWhereRaw("email LIKE ? ESCAPE '!'", ['%'.$search.'%']));
        }
        if (! empty($data['status'])) $query->where('is_suspended', $data['status'] === 'suspended');
        match ($data['sort'] ?? 'newest') {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'name' => $query->orderBy('name')->orderBy('id'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };
        return response()->json($query->paginate(20));
    }

    public function show(int $id)
    {
        return response()->json(['user' => $this->members()->findOrFail($id)]);
    }

    public function update(Request $request, int $id)
    {
        if (is_string($request->input('email'))) $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($id)],
            'current_password' => ['required', 'string', 'current_password'],
        ]);
        Administration::locked(function () use ($request, $id, $data) {
            $actor = User::findOrFail($request->user()->id);
            abort_unless($actor->is_admin && ! $actor->is_suspended, 403);
            $user = User::findOrFail($id);
            if ($user->email !== $data['email']) {
                DB::table('password_reset_tokens')->where('email', $user->email)->delete();
                $user->email_verified_at = null;
                $user->email_verification_required = true;
                $user->email_verification_nonce = \Illuminate\Support\Str::random(64);
            }
            $user->name = $data['name'];
            $user->email = $data['email'];
            $user->save();
            DB::table('admin_activities')->insert(['actor_id' => $actor->id, 'target_id' => $user->id, 'action' => 'update_user', 'reason' => null, 'created_at' => now()]);
        });
        return response()->json(['message' => '회원 정보를 수정했습니다.']);
    }

    public function role(Request $request, int $id)
    {
        $data = $request->validate(['is_admin' => ['required', 'boolean'], 'current_password' => ['required', 'string', 'current_password']]);
        Administration::locked(function () use ($request, $id, $data) {
            $actor = User::findOrFail($request->user()->id);
            abort_unless($actor->is_admin && ! $actor->is_suspended, 403);
            $user = User::findOrFail($id);
            if ($user->id === $actor->id || ($data['is_admin'] && $user->is_suspended) || (! $data['is_admin'] && $user->is_admin && User::where('is_admin', true)->count() <= 1)) {
                throw ValidationException::withMessages(['is_admin' => '해당 권한은 변경할 수 없습니다.']);
            }
            if ((bool) $user->is_admin === (bool) $data['is_admin']) throw ValidationException::withMessages(['is_admin' => '이미 해당 권한입니다.']);
            $user->is_admin = $data['is_admin'];
            $user->session_version++;
            $user->setRememberToken(\Illuminate\Support\Str::random(60));
            $user->save();
            DB::table('admin_activities')->insert(['actor_id' => $actor->id, 'target_id' => $user->id, 'action' => $data['is_admin'] ? 'grant_admin' : 'revoke_admin', 'reason' => null, 'created_at' => now()]);
        });
        return response()->json(['message' => '권한을 변경했습니다.']);
    }

    public function passwordReset(Request $request, int $id)
    {
        $request->validate(['current_password' => ['required', 'string', 'current_password']]);
        $target = User::findOrFail($id);
        if ($target->is_suspended) throw ValidationException::withMessages(['email' => '정지된 회원에게는 발송할 수 없습니다.']);
        try { $status = \Illuminate\Support\Facades\Password::sendResetLink(['email' => $target->email]); }
        catch (\Throwable $exception) { return response()->json(['message' => '메일 발송에 실패했습니다. 나중에 다시 시도해 주세요.'], 503); }
        if ($status !== \Illuminate\Support\Facades\Password::RESET_LINK_SENT) return response()->json(['message' => '요청이 너무 잦습니다. 잠시 후 다시 시도해 주세요.'], 429);
        DB::table('admin_activities')->insert(['actor_id' => $request->user()->id, 'target_id' => $id, 'action' => 'password_reset_mail', 'reason' => null, 'created_at' => now()]);
        return response()->json(['message' => '비밀번호 재설정 메일을 보냈습니다.']);
    }

    public function destroy(Request $request, int $id)
    {
        $request->validate(['current_password' => ['required', 'string', 'current_password'], 'confirmation' => ['required', Rule::in(['삭제'])]]);
        Administration::locked(function () use ($request, $id) {
            $actor = User::findOrFail($request->user()->id);
            abort_unless($actor->is_admin && ! $actor->is_suspended, 403);
            $user = User::findOrFail($id);
            if ($user->id === $actor->id || ($user->is_admin && User::where('is_admin', true)->count() <= 1)) throw ValidationException::withMessages(['confirmation' => '해당 회원은 삭제할 수 없습니다.']);
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            $user->delete();
            DB::table('admin_activities')->insert(['actor_id' => $actor->id, 'target_id' => $id, 'action' => 'delete_user', 'reason' => null, 'created_at' => now()]);
        });
        return response()->json(['message' => '회원을 삭제했습니다.']);
    }

    public function status(Request $request, int $id)
    {
        $data = $request->validate(['suspended' => ['required', 'boolean'], 'reason' => ['required', 'string', 'min:2', 'max:500']]);
        Administration::locked(function () use ($request, $id, $data) {
            $actor = User::findOrFail($request->user()->id);
            abort_unless($actor->is_admin && ! $actor->is_suspended, 403);
            $target = User::findOrFail($id);
            if ($target->is_admin || $actor->id === $target->id) {
                throw ValidationException::withMessages(['suspended' => '관리자 계정의 상태는 변경할 수 없습니다.']);
            }
            if ((bool) $target->is_suspended === (bool) $data['suspended']) {
                throw ValidationException::withMessages(['suspended' => '이미 해당 상태입니다.']);
            }
            $target->is_suspended = $data['suspended'];
            $target->session_version++;
            $target->setRememberToken(\Illuminate\Support\Str::random(60));
            $target->save();
            DB::table('admin_activities')->insert(['actor_id' => $actor->id, 'target_id' => $target->id, 'action' => $data['suspended'] ? 'suspend' : 'restore', 'reason' => trim($data['reason']), 'created_at' => now()]);
        });
        return response()->json(['message' => '회원 상태를 변경했습니다.']);
    }

    public function activities()
    {
        return response()->json(DB::table('admin_activities')->select('id', 'actor_id', 'target_id', 'action', 'reason', 'created_at')->orderByDesc('id')->paginate(20));
    }
}
