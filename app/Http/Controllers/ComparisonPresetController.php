<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ComparisonPresetController extends Controller
{
    private function values(Request $request, ?int $id = null): array
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:60'], 'conditions' => ['required', 'array']]);
        $name = trim($input['name']);
        if ($name === '') throw ValidationException::withMessages(['name' => '이름을 입력해 주세요.']);
        $key = mb_strtolower($name, 'UTF-8');
        $query = DB::table('comparison_presets')->where('user_id', $request->user()->id)->where('name_key', $key);
        if ($id !== null) $query->where('id', '!=', $id);
        if ($query->exists()) throw ValidationException::withMessages(['name' => '이미 사용 중인 이름입니다.']);
        $conditions = $input['conditions'];
        if (array_diff(array_keys($conditions), ['codes', 'mode', 'scope', 'year', 'basis', 'metric'])) throw ValidationException::withMessages(['conditions' => '허용되지 않는 조건입니다.']);
        Validator::make($conditions, [
            'codes' => ['required', 'array', 'min:2', 'max:3'], 'codes.*' => ['required', 'string', 'distinct', 'regex:/\A[0-9]{8}\z/'],
            'mode' => ['required', 'in:annual,quarter'], 'scope' => ['required', 'in:CFS,OFS'],
            'year' => ['required', 'string', 'regex:/\A\d{4}\z/', 'integer', 'min:2015', 'max:'.now()->year],
            'basis' => ['required', 'in:quarter,cumulative'],
            'metric' => ['required', 'in:revenue,operating,profit,revenue_growth,operating_growth,profit_growth,operating_margin,net_margin,roe,roa,debt_ratio,current_ratio'],
        ])->validate();
        if ($conditions['mode'] === 'quarter' && (int) $conditions['year'] < 2017) throw ValidationException::withMessages(['year' => '분기 비교는 2017년부터 가능합니다.']);
        if (DB::table('companies')->whereIn('corp_code', $conditions['codes'])->where('is_active', true)->count() !== count($conditions['codes'])) throw ValidationException::withMessages(['codes' => '비교 기업을 확인해 주세요.']);
        return ['name' => $name, 'name_key' => $key, 'conditions' => json_encode($conditions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
    }

    public function index(Request $request)
    {
        $rows = DB::table('comparison_presets')->where('user_id', $request->user()->id)->orderBy('id')->get(['id', 'name', 'version', 'conditions']);
        foreach ($rows as $row) $row->conditions = json_decode($row->conditions, true, 512, JSON_THROW_ON_ERROR);
        return response()->json(['presets' => $rows]);
    }

    public function store(Request $request)
    {
        $id = DB::transaction(function () use ($request) {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            if (DB::table('comparison_presets')->where('user_id', $request->user()->id)->count() >= 20) throw ValidationException::withMessages(['name' => '저장 조건은 최대 20개입니다.']);
            return DB::table('comparison_presets')->insertGetId($this->values($request) + ['user_id' => $request->user()->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        });
        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $query = DB::table('comparison_presets')->where('user_id', $request->user()->id)->where('id', $id);
            if (! $query->exists()) abort(404);
            $query->update($this->values($request, $id) + ['updated_at' => now()]);
        });
        return response()->json(['updated' => true]);
    }

    public function destroy(Request $request, int $id)
    {
        if (! DB::table('comparison_presets')->where('user_id', $request->user()->id)->where('id', $id)->delete()) abort(404);
        return response()->json(['deleted' => true]);
    }
}
