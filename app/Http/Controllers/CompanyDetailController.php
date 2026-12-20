<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Services\DartReadException;
use App\Services\DartReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CompanyDetailController extends Controller
{
    private function company(string $code): Company
    {
        Validator::make(['corp_code' => $code], ['corp_code' => ['required', 'regex:/\A[0-9]{8}\z/']])->validate();
        return Company::query()->select(['corp_code', 'corp_name', 'stock_code'])->where('corp_code', $code)->where('is_active', true)->firstOrFail();
    }

    public function show(string $corp_code, DartReadService $dart): JsonResponse
    {
        $company = $this->company($corp_code);
        try {
            $result = $dart->company($corp_code);
            return response()->json(['company' => $company, ...$result]);
        } catch (DartReadException $exception) {
            return response()->json(['company' => $company, 'error' => ['code' => $exception->reason]], $exception->httpStatus);
        }
    }

    public function statements(Request $request, string $corp_code, DartReadService $dart): JsonResponse
    {
        $this->company($corp_code);
        $params = Validator::make($request->query(), [
            'year' => ['required', 'string', 'regex:/\A[0-9]{4}\z/', 'integer', 'min:2015', 'max:'.(int) now()->year],
            'report' => ['required', 'string', 'in:11011,11012,11013,11014'],
            'scope' => ['required', 'string', 'in:CFS,OFS'],
        ])->validate();
        try {
            $result = $dart->statements($corp_code, $params['year'], $params['report'], $params['scope']);
            return response()->json(['conditions' => $params, ...$result]);
        } catch (DartReadException $exception) {
            return response()->json(['error' => ['code' => $exception->reason]], $exception->httpStatus);
        }
    }

    public function trends(Request $request, string $corp_code, DartReadService $dart): JsonResponse
    {
        $this->company($corp_code);
        $params = Validator::make($request->query(), [
            'scope' => ['required', 'string', 'in:CFS,OFS'],
        ])->validate();

        try {
            $years = [];
            // Use completed calendar years only; each annual statement shares the
            // existing cache, lock, expiry and stale-on-error policy.
            for ($year = (int) now()->year - 5; $year < (int) now()->year; $year++) {
                if ($year < 2015) continue;
                $result = $dart->statements($corp_code, (string) $year, '11011', $params['scope']);
                $rows = $result['data'];
                $years[] = [
                    'year' => $year,
                    'data' => $rows === null ? null : array_values(array_filter($rows, fn ($row) => in_array($row['sj_div'], ['IS', 'CIS'], true))),
                    'meta' => $result['meta'],
                ];
            }

            return response()->json(['conditions' => $params + ['report' => '11011'], 'data' => $years]);
        } catch (DartReadException $exception) {
            return response()->json(['error' => ['code' => $exception->reason]], $exception->httpStatus);
        }
    }
}
