<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WatchlistGroupController extends Controller
{
    private function lockedUser(Request $request): void
    {
        DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
    }

    private function group(Request $request, int $id)
    {
        return DB::table('watchlist_groups')->where('user_id', $request->user()->id)->where('id', $id)->first() ?? abort(404);
    }

    private function name(Request $request, ?int $id = null): array
    {
        $name = trim($request->validate(['name' => ['required', 'string', 'max:60']])['name']);
        if ($name === '') throw ValidationException::withMessages(['name' => '그룹 이름을 입력해 주세요.']);
        $key = mb_strtolower($name, 'UTF-8');
        $duplicate = DB::table('watchlist_groups')->where('user_id', $request->user()->id)->where('name_key', $key);
        if ($id !== null) $duplicate->where('id', '!=', $id);
        if ($duplicate->exists()) throw ValidationException::withMessages(['name' => '이미 사용 중인 그룹 이름입니다.']);
        return ['name' => $name, 'name_key' => $key];
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['groups' => DB::table('watchlist_groups')->where('user_id', $request->user()->id)->orderBy('name')->orderBy('id')->get(['id', 'name'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $group = DB::transaction(function () use ($request) {
            $this->lockedUser($request);
            $values = $this->name($request);
            $id = DB::table('watchlist_groups')->insertGetId($values + ['user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            return ['id' => $id, 'name' => $values['name']];
        });
        return response()->json(['group' => $group], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $group = DB::transaction(function () use ($request, $id) {
            $this->lockedUser($request);
            $this->group($request, $id);
            $values = $this->name($request, $id);
            DB::table('watchlist_groups')->where('id', $id)->where('user_id', $request->user()->id)->update($values + ['updated_at' => now()]);
            return ['id' => $id, 'name' => $values['name']];
        });
        return response()->json(['group' => $group]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        DB::transaction(function () use ($request, $id) {
            $this->lockedUser($request);
            $this->group($request, $id);
            DB::table('watchlist_groups')->where('id', $id)->where('user_id', $request->user()->id)->delete();
        });
        return response()->json(['deleted' => true]);
    }

    public function move(Request $request, string $corp_code): JsonResponse
    {
        $data = $request->validate(['group_id' => ['present', 'nullable', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $data, $corp_code) {
            $this->lockedUser($request);
            if ($data['group_id'] !== null) $this->group($request, (int) $data['group_id']);
            $company = Company::where('corp_code', $corp_code)->firstOrFail();
            $query = DB::table('watchlists')->where('user_id', $request->user()->id)->where('company_id', $company->id);
            if (! $query->exists()) abort(404);
            $query->update(['group_id' => $data['group_id'], 'updated_at' => now()]);
        });
        return response()->json(['moved' => true]);
    }

    public function bulk(Request $request): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:move,remove'],
            'companies' => ['required', 'array', 'min:1', 'max:500'],
            'companies.*' => ['required', 'string', 'distinct', 'regex:/\A[0-9]{8}\z/'],
            'group_id' => ['exclude_unless:action,move', 'present', 'nullable', 'integer', 'min:1'],
        ]);
        DB::transaction(function () use ($request, $data) {
            $this->lockedUser($request);
            if ($data['action'] === 'move' && $data['group_id'] !== null) $this->group($request, (int) $data['group_id']);
            $ids = DB::table('watchlists')->join('companies', 'companies.id', '=', 'watchlists.company_id')
                ->where('watchlists.user_id', $request->user()->id)->whereIn('companies.corp_code', $data['companies'])
                ->lockForUpdate()->pluck('watchlists.id');
            if ($ids->count() !== count($data['companies'])) abort(404);
            $query = DB::table('watchlists')->where('user_id', $request->user()->id)->whereIn('id', $ids);
            if ($data['action'] === 'remove') $query->delete();
            else $query->update(['group_id' => $data['group_id'], 'updated_at' => now()]);
        });
        return response()->json(['updated' => count($data['companies'])]);
    }
}
