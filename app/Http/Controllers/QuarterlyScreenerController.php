<?php

namespace App\Http\Controllers;

use App\Services\FinancialSortKeyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class QuarterlyScreenerController extends Controller
{
    private const AMOUNTS = ['revenue', 'operating', 'profit'];
    private const RATIOS = ['revenue_growth', 'operating_growth', 'profit_growth', 'operating_margin', 'net_margin', 'roe', 'roa', 'debt_ratio', 'current_ratio'];

    public function index(Request $request) { return $this->respond($request, false); }
    public function export(Request $request) { return $this->respond($request, true); }

    private function ratioKey(string $value, FinancialSortKeyContext $keys): ?string
    {
        if (! preg_match('/\A(-?)(\d{1,129})(?:\.(\d{1,2}))?\z/', $value, $m)) return null;
        return $keys->scaled($m[1].$m[2].str_pad($m[3] ?? '', 2, '0'));
    }

    private function respond(Request $request, bool $export)
    {
        $keys = new FinancialSortKeyContext();
        $fields = [...self::AMOUNTS, ...self::RATIOS];
        $rules = ['year' => ['required', 'integer', 'min:2015', 'max:'.now()->year],
            'quarter' => ['required', 'integer', 'between:1,4'], 'basis' => ['required', 'in:quarter,cumulative'],
            'scope' => ['required', 'in:CFS,OFS'], 'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['sometimes', 'required', 'in:corp_name,stock_code,'.implode(',', $fields)],
            'direction' => ['sometimes', 'required', 'in:asc,desc'], 'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100']];
        foreach ($fields as $field) foreach (['min', 'max'] as $suffix) $rules[$field.'_'.$suffix] = ['nullable', 'string', 'max:140'];
        $p = Validator::make($request->query(), $rules)->validate();
        $query = DB::table('quarterly_screener_values as qsv')
            ->join('financial_snapshots as fs', 'fs.id', '=', 'qsv.snapshot_id')
            ->join('companies as c', 'c.id', '=', 'fs.company_id')
            ->where('c.is_active', true)->where('qsv.year', $p['year'])->where('qsv.quarter', $p['quarter'])
            ->where('qsv.scope', $p['scope'])->where('qsv.basis', $p['basis']);
        $coverage = (clone $query)->count();
        if (isset($p['q']) && trim($p['q']) !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($p['q']));
            $query->where(fn ($q) => $q->whereRaw("c.corp_name LIKE ? ESCAPE '!'", ['%'.$escaped.'%'])->orWhereRaw("c.stock_code LIKE ? ESCAPE '!'", [$escaped.'%']));
        }
        $amountUsed = in_array($p['sort'] ?? '', self::AMOUNTS, true);
        foreach ($fields as $field) {
            $bounds = [];
            foreach (['min' => '>=', 'max' => '<='] as $suffix => $operator) {
                $name = $field.'_'.$suffix;
                if (! isset($p[$name])) continue;
                $key = in_array($field, self::AMOUNTS, true) ? $keys->amount($p[$name]) : $this->ratioKey($p[$name], $keys);
                if ($key === null) throw ValidationException::withMessages([$name => '숫자 범위를 확인해 주세요.']);
                if (in_array($field, self::AMOUNTS, true)) $amountUsed = true;
                $bounds[$suffix] = $key;
                $query->where('qsv.'.$field.'_sort', $operator, $key);
            }
            if (isset($bounds['min'], $bounds['max']) && strcmp($bounds['min'], $bounds['max']) > 0) throw ValidationException::withMessages([$field.'_min' => '최솟값은 최댓값보다 클 수 없습니다.']);
        }
        if ($amountUsed) $query->where('qsv.currency', 'KRW');
        $sort = $p['sort'] ?? 'corp_name'; $direction = $p['direction'] ?? 'asc';
        $column = in_array($sort, ['corp_name', 'stock_code'], true) ? 'c.'.$sort : 'qsv.'.$sort.'_sort';
        if (! in_array($sort, ['corp_name', 'stock_code'], true)) $query->orderByRaw("CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END");
        $query->orderBy($column, $direction)->orderBy('c.corp_code');
        $columns = ['c.corp_code', 'c.corp_name', 'c.stock_code', 'qsv.currency', 'qsv.status', 'qsv.source', 'qsv.period_start', 'qsv.period_end', 'qsv.collected_at'];
        foreach ($fields as $field) $columns[] = 'qsv.'.$field.'_value as '.$field;
        if ($export) {
            if (! (clone $query)->exists()) throw ValidationException::withMessages(['export' => '다운로드할 자료가 없습니다.']);
            return response()->streamDownload(function () use ($query, $columns, $p, $fields, $keys) {
                $out = fopen('php://output', 'wb'); fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['기업명', '종목코드', '고유번호', '사업연도', '분기', '실적 기준', '재무제표', '통화', '기간 시작', '기간 종료', '상태', '출처', ...array_map(fn ($field) => in_array($field, self::RATIOS, true) ? $field.'(%)' : $field, $fields)], ',', '"', '', "\r\n");
                foreach ($query->select($columns)->cursor() as $row) {
                    $values = [$row->corp_name, $row->stock_code, $row->corp_code, $p['year'], $p['quarter'], $p['basis'], $p['scope'], $row->currency, $row->period_start, $row->period_end, $row->status, $row->source];
                    foreach ($fields as $field) {
                        $v = $row->$field;
                        if ($v !== null && in_array($field, self::RATIOS, true)) {
                            $negative = str_starts_with((string) $v, '-');
                            $digits = str_pad(ltrim((string) $v, '-'), 3, '0', STR_PAD_LEFT);
                            $v = ($negative ? '-' : '').substr($digits, 0, -2).'.'.substr($digits, -2);
                        }
                        $values[] = $v;
                    }
                    foreach ($values as $i => &$value) {
                        if ($value === null || $value === '') { $value = ''; continue; }
                        $value = (string) $value;
                        if ($i === 1 || $i === 2) $value = "'".$value;
                        elseif ($i >= 12) {
                            if (! preg_match('/\A-?\d+(?:\.\d+)?\z/', $value) || strlen(ltrim(str_replace(['-', '.'], '', $value), '0')) > 15) $value = "'".$value;
                        } elseif (preg_match('/\A[\s\x00-\x1f]*[=+\-@]/u', $value)) $value = "'".$value;
                    }
                    unset($value);
                    fputcsv($out, $values, ',', '"', '', "\r\n");
                }
                fclose($out);
            }, 'quarterly-screener.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }
        $page = $query->paginate((int) ($p['per_page'] ?? 20), $columns, 'page', (int) ($p['page'] ?? 1));
        return response()->json(['data' => $page->items(), 'pagination' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()], 'coverage' => ['count' => $coverage], 'conditions' => ['year' => (int) $p['year'], 'quarter' => (int) $p['quarter'], 'scope' => $p['scope'], 'basis' => $p['basis']], 'amount_currency' => 'KRW', 'ratio_scale' => 100]);
    }
}
