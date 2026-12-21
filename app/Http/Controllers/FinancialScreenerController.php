<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FinancialScreenerController extends Controller
{
    private const AMOUNTS = ['revenue', 'operating', 'profit'];
    private const RATIOS = ['roe', 'roa', 'net_margin', 'debt_ratio', 'current_ratio', 'revenue_growth', 'operating_growth', 'profit_growth'];

    public function __invoke(Request $request): JsonResponse
    {
        $rules = ['year' => ['required', 'integer', 'min:2015', 'max:'.now()->year], 'scope' => ['required', 'in:CFS,OFS'],
            'q' => ['nullable', 'string', 'max:100'], 'sort' => ['sometimes', 'required', 'in:corp_name,stock_code,'.implode(',', [...self::AMOUNTS, ...self::RATIOS])],
            'direction' => ['sometimes', 'required', 'in:asc,desc'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
        foreach (self::AMOUNTS as $field) foreach (['min', 'max'] as $op) $rules[$field.'_'.$op] = ['nullable', 'regex:/\A-?\d{1,17}\z/'];
        foreach (self::RATIOS as $field) foreach (['min', 'max'] as $op) $rules[$field.'_'.$op] = ['nullable', 'regex:/\A-?\d{1,14}(?:\.\d{1,2})?\z/'];
        $params = Validator::make($request->query(), $rules)->validate();
        $sort = $params['sort'] ?? 'corp_name'; $direction = $params['direction'] ?? 'asc';
        $base = DB::table('financial_snapshots as fs')->join('companies as c', 'c.id', '=', 'fs.company_id')
            ->where('c.is_active', true)->where('fs.year', $params['year'])->where('fs.scope', $params['scope'])->where('fs.report', '11011');
        $coverage = (clone $base)->selectRaw('count(*) as count, sum(case when fs.complete = 0 then 1 else 0 end) as incomplete, min(fs.collected_at) as oldest, max(fs.collected_at) as newest')->first();
        $coverage->count = (int) $coverage->count;
        $coverage->incomplete = (int) $coverage->incomplete;
        $coverage->active_companies = DB::table('companies')->where('is_active', true)->count();
        $coverage->latest_run = DB::table('financial_sync_runs')->where('year', $params['year'])->orderByDesc('id')->first(['status', 'processed', 'success', 'missing', 'failed', 'updated_at']);
        $query = clone $base;
        if (isset($params['q']) && trim($params['q']) !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($params['q']));
            $query->where(fn ($q) => $q->whereRaw("c.corp_name LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])->orWhereRaw("c.stock_code LIKE ? ESCAPE '!'", [$escaped.'%']));
        }
        $amountUsed = in_array($sort, self::AMOUNTS, true); $bounds = [];
        foreach ([...self::AMOUNTS, ...self::RATIOS] as $field) {
            foreach (['min' => '>=', 'max' => '<='] as $suffix => $operator) {
                $key = $field.'_'.$suffix;
                if (! isset($params[$key])) continue;
                if (in_array($field, self::AMOUNTS, true)) { $amountUsed = true; $value = (int) $params[$key]; }
                else {
                    $text = $params[$key]; $negative = str_starts_with($text, '-');
                    [$whole, $fraction] = array_pad(explode('.', ltrim($text, '-'), 2), 2, '');
                    $value = ((int) $whole * 100 + (int) str_pad($fraction, 2, '0')) * ($negative ? -1 : 1);
                }
                $bounds[$field][$suffix] = $value;
                $query->where('fs.'.$field, $operator, $value);
            }
        }
        foreach ($bounds as $field => $range) {
            if (isset($range['min'], $range['max']) && $range['min'] > $range['max']) throw ValidationException::withMessages([$field.'_min' => '최솟값은 최댓값보다 클 수 없습니다.']);
        }
        if ($amountUsed) $query->where('fs.currency', 'KRW');
        $column = in_array($sort, ['corp_name', 'stock_code'], true) ? 'c.'.$sort : 'fs.'.$sort;
        if (! in_array($sort, ['corp_name', 'stock_code'], true)) $query->orderByRaw("CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END");
        $page = $query->orderBy($column, $direction)->orderBy('c.corp_code')->paginate((int) ($params['per_page'] ?? 20), ['c.corp_code', 'c.corp_name', 'c.stock_code', 'fs.currency', 'fs.collected_at', 'fs.complete', ...array_map(fn ($field) => 'fs.'.$field, [...self::AMOUNTS, ...self::RATIOS])], 'page', (int) ($params['page'] ?? 1));
        $data = array_map(function ($item) {
            foreach ([...self::AMOUNTS, ...self::RATIOS] as $field) if ($item->$field !== null) $item->$field = (string) $item->$field;
            return $item;
        }, $page->items());
        return response()->json(['data' => $data, 'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()], 'coverage' => $coverage, 'amount_currency' => 'KRW', 'ratio_scale' => 100]);
    }
}
