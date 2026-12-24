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
