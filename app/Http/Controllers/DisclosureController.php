<?php

namespace App\Http\Controllers;

use App\Services\DartReadException;
use App\Services\DartReadService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DisclosureController extends Controller
{
    public function __invoke(Request $request, DartReadService $dart): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'corp_code' => ['sometimes', 'required', 'string', 'regex:/\A[0-9]{8}\z/'],
            'start_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'market' => ['sometimes', 'required', 'string', 'in:Y,K,N,E'],
            'type' => ['sometimes', 'required', 'string', 'in:A,B,C,D,E,F,G,H,I,J'],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:99999'],
        ])->validate();
        $end = isset($input['end_date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $input['end_date']) : CarbonImmutable::today();
        $start = isset($input['start_date']) ? CarbonImmutable::createFromFormat('!Y-m-d', $input['start_date']) : $end->subDays(29);
        if ($start->gt($end)) throw ValidationException::withMessages(['start_date' => '시작일은 종료일보다 늦을 수 없습니다.']);
        if (! isset($input['corp_code']) && $start->lt($end->subMonthsNoOverflow(3))) throw ValidationException::withMessages(['start_date' => '기업을 선택하지 않으면 최대 3개월까지 조회할 수 있습니다.']);
        $page = (int) ($input['page'] ?? 1);
        $params = [
            'bgn_de' => $start->format('Ymd'), 'end_de' => $end->format('Ymd'),
            'last_reprt_at' => 'N', 'sort' => 'date', 'sort_mth' => 'desc',
            'page_no' => (string) $page, 'page_count' => '20',
        ];
        foreach (['corp_code' => 'corp_code', 'market' => 'corp_cls', 'type' => 'pblntf_ty'] as $source => $target) {
            if (isset($input[$source])) $params[$target] = $input[$source];
        }
        try {
            $result = $dart->disclosures($params);
            return response()->json([
                'conditions' => ['corp_code' => $input['corp_code'] ?? null, 'start_date' => $start->format('Y-m-d'), 'end_date' => $end->format('Y-m-d'), 'market' => $input['market'] ?? null, 'type' => $input['type'] ?? null],
                'data' => $result['data']['items'] ?? [],
                'pagination' => $result['data']['pagination'] ?? ['page_no' => $page, 'page_count' => 20, 'total_count' => 0, 'total_page' => 0],
                'meta' => $result['meta'],
            ]);
        } catch (DartReadException $exception) {
            return response()->json(['error' => ['code' => $exception->reason]], $exception->httpStatus);
        }
    }
}
