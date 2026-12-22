<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinancialScreenerController extends Controller
{
    private const AMOUNTS = ['revenue', 'operating', 'profit'];
    private const RATIOS = ['roe', 'roa', 'net_margin', 'debt_ratio', 'current_ratio', 'revenue_growth', 'operating_growth', 'profit_growth'];

    public function __invoke(Request $request): JsonResponse
    {
        return $this->respond($request, false);
    }

    public function export(Request $request): StreamedResponse
    {
        return $this->respond($request, true);
    }

    private function respond(Request $request, bool $export): JsonResponse|StreamedResponse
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
        $coverage->latest_run = DB::table('financial_sync_runs')->where('year', $params['year'])->where('report', '11011')->orderByDesc('id')->first(['status', 'processed', 'success', 'missing', 'failed', 'updated_at']);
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
        $columns = ['c.corp_code', 'c.corp_name', 'c.stock_code', 'fs.currency', 'fs.collected_at', 'fs.complete', ...array_map(fn ($field) => 'fs.'.$field, [...self::AMOUNTS, ...self::RATIOS])];
        $query->orderBy($column, $direction)->orderBy('c.corp_code');
        if ($export) {
            if (! (clone $query)->exists()) throw ValidationException::withMessages(['export' => '다운로드할 자료가 없습니다.']);
            return response()->streamDownload(function () use ($query, $columns, $params) {
                $out = fopen('php://output', 'wb'); fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['기업명', '종목코드', '고유번호', '사업연도', '보고서', '재무제표', '통화', '금액 단위', '수집일', '매출액', '영업이익', '당기순이익', 'ROE(%)', 'ROA(%)', '순이익률(%)', '부채비율(%)', '유동비율(%)', '매출액 증가율(%)', '영업이익 증가율(%)', '당기순이익 증가율(%)'], ',', '"', '', "\r\n");
                foreach ($query->select($columns)->cursor() as $row) {
                    $values = [$row->corp_name, $row->stock_code, $row->corp_code, $params['year'], '사업보고서 (11011)', $params['scope'], $row->currency, '원문 통화 단위', $row->collected_at];
                    foreach (self::AMOUNTS as $field) $values[] = $row->$field === null ? '' : (string) $row->$field;
                    foreach (self::RATIOS as $field) {
                        if ($row->$field === null) { $values[] = ''; continue; }
                        $raw = (string) $row->$field; $negative = str_starts_with($raw, '-'); $digits = str_pad(ltrim($raw, '-'), 3, '0', STR_PAD_LEFT);
                        $values[] = ($negative ? '-' : '').substr($digits, 0, -2).'.'.substr($digits, -2);
                    }
                    foreach ($values as $index => &$value) {
                        if ($value === null || $value === '') { $value = ''; continue; }
                        $value = (string) $value;
                        if ($index === 1 || $index === 2) $value = "'".$value;
                        elseif ($index >= 9) {
                            if (! preg_match('/\A-?\d+(?:\.\d+)?\z/', $value) || strlen(ltrim(str_replace(['-', '.'], '', $value), '0')) > 15) $value = "'".$value;
                        } elseif (preg_match('/\A[\s\x00-\x1f]*[=+\-@]/u', $value)) $value = "'".$value;
                    }
                    unset($value);
                    fputcsv($out, $values, ',', '"', '', "\r\n");
                }
                fclose($out);
            }, 'financial-screener.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }
        $page = $query->paginate((int) ($params['per_page'] ?? 20), $columns, 'page', (int) ($params['page'] ?? 1));
        $data = array_map(function ($item) {
            foreach ([...self::AMOUNTS, ...self::RATIOS] as $field) if ($item->$field !== null) $item->$field = (string) $item->$field;
            return $item;
        }, $page->items());
        return response()->json(['data' => $data, 'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()], 'coverage' => $coverage, 'amount_currency' => 'KRW', 'ratio_scale' => 100]);
    }
}
