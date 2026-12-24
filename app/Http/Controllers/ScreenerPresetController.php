<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use App\Services\FinancialSortKey;

class ScreenerPresetController extends Controller
{
    private const FIELDS = ['revenue', 'operating', 'profit', 'roe', 'roa', 'net_margin', 'debt_ratio', 'current_ratio', 'revenue_growth', 'operating_growth', 'profit_growth', 'operating_margin'];

    private function values(Request $request, ?int $id = null): array
    {
        $input = $request->validate(['name' => ['required', 'string', 'max:60'], 'conditions' => ['required', 'array']]);
        $name = trim($input['name']);
        if ($name === '') throw ValidationException::withMessages(['name' => '이름을 입력해 주세요.']);
        $key = mb_strtolower($name, 'UTF-8');
        $existing = DB::table('screener_presets')->where('user_id', $request->user()->id)->where('name_key', $key);
        if ($id !== null) $existing->where('id', '!=', $id);
        if ($existing->exists()) throw ValidationException::withMessages(['name' => '이미 사용 중인 이름입니다.']);
        $conditions = $input['conditions'];
        foreach ($conditions as $field => $value) if ($value === null) $conditions[$field] = '';
        $allowed = ['mode', 'quarter', 'basis', 'year', 'scope', 'q', 'sort', 'direction'];
        foreach (self::FIELDS as $field) foreach (['min', 'max'] as $suffix) $allowed[] = $field.'_'.$suffix;
        if (array_diff(array_keys($conditions), $allowed)) throw ValidationException::withMessages(['conditions' => '허용되지 않는 조건입니다.']);
        $mode = $conditions['mode'] ?? '';
        $fields = $mode === 'quarter' ? self::FIELDS : array_diff(self::FIELDS, ['operating_margin']);
        $rules = [
            'mode' => ['required', 'in:annual,quarter'], 'year' => ['required', 'string', 'regex:/\A\d{4}\z/', 'integer', 'min:2015', 'max:'.now()->year],
            'quarter' => ['required', 'string', 'in:1,2,3,4'], 'basis' => ['required', 'in:quarter,cumulative'],
            'scope' => ['required', 'in:CFS,OFS'], 'q' => ['present', 'string', 'max:100'],
            'sort' => ['required', 'in:corp_name,stock_code,'.implode(',', $fields)], 'direction' => ['required', 'in:asc,desc'],
        ];
        foreach (self::FIELDS as $field) foreach (['min', 'max'] as $suffix) {
            $amount = in_array($field, ['revenue', 'operating', 'profit'], true);
            $pattern = $mode === 'quarter'
                ? ($amount ? '/\A-?(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d+)?\z/' : '/\A-?\d{1,129}(?:\.\d{1,2})?\z/')
                : ($amount ? '/\A-?\d{1,17}\z/' : '/\A-?\d{1,14}(?:\.\d{1,2})?\z/');
            $rules[$field.'_'.$suffix] = ['nullable', 'string', 'regex:'.$pattern];
        }
        Validator::make($conditions, $rules)->validate();
        foreach (self::FIELDS as $field) {
            $bounds = [];
            foreach (['min', 'max'] as $suffix) {
                $value = $conditions[$field.'_'.$suffix] ?? '';
                if ($value === '') continue;
                if (in_array($field, ['revenue', 'operating', 'profit'], true)) {
                    $sortKey = FinancialSortKey::fromAmount($value);
                } else {
                    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
                    $sortKey = FinancialSortKey::fromScaled($whole.str_pad($fraction, 2, '0'));
                }
                if ($sortKey === null) throw ValidationException::withMessages([$field.'_'.$suffix => '숫자 범위를 확인해 주세요.']);
                $bounds[$suffix] = $sortKey;
            }
            if (isset($bounds['min'], $bounds['max']) && strcmp($bounds['min'], $bounds['max']) > 0) throw ValidationException::withMessages([$field.'_min' => '최솟값은 최댓값보다 클 수 없습니다.']);
        }
        return ['name' => $name, 'name_key' => $key, 'conditions' => json_encode($conditions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
    }

    public function index(Request $request)
    {
        $rows = DB::table('screener_presets')->where('user_id', $request->user()->id)->orderBy('id')->get(['id', 'name', 'version', 'conditions']);
        foreach ($rows as $row) $row->conditions = json_decode($row->conditions, true, 512, JSON_THROW_ON_ERROR);
        return response()->json(['presets' => $rows]);
    }

    public function store(Request $request)
    {
        $id = DB::transaction(function () use ($request) {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            if (DB::table('screener_presets')->where('user_id', $request->user()->id)->count() >= 20) throw ValidationException::withMessages(['name' => '저장 조건은 최대 20개입니다.']);
            return DB::table('screener_presets')->insertGetId($this->values($request) + ['user_id' => $request->user()->id, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        });
        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $row = DB::table('screener_presets')->where('user_id', $request->user()->id)->where('id', $id)->first();
            if (! $row) abort(404);
            DB::table('screener_presets')->where('user_id', $request->user()->id)->where('id', $id)->update($this->values($request, $id) + ['updated_at' => now()]);
        });
        return response()->json(['updated' => true]);
    }

    public function destroy(Request $request, int $id)
    {
        $deleted = DB::table('screener_presets')->where('user_id', $request->user()->id)->where('id', $id)->delete();
        if (! $deleted) abort(404);
        return response()->json(['deleted' => true]);
    }
}
