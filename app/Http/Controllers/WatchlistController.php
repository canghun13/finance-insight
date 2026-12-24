<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WatchlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $companies = Company::query()
            ->join('watchlists', 'companies.id', '=', 'watchlists.company_id')
            ->where('watchlists.user_id', $request->user()->id)
            ->orderBy('companies.corp_name')->orderBy('companies.id')
            ->get(['companies.corp_code', 'companies.corp_name', 'companies.stock_code', 'companies.is_active', 'watchlists.group_id']);

        return response()->json(['companies' => $companies]);
    }

    public function store(Request $request, string $corp_code): JsonResponse
    {
        $created = DB::transaction(function () use ($request, $corp_code) {
            $company = Company::where('corp_code', $corp_code)->lockForUpdate()->firstOrFail();
            if (! $company->is_active) {
                abort(422, '비활성 기업은 관심기업으로 등록할 수 없습니다.');
            }

            return DB::table('watchlists')->insertOrIgnore([
                'user_id' => $request->user()->id,
                'company_id' => $company->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['created' => (bool) $created], $created ? 201 : 200);
    }

    public function destroy(Request $request, string $corp_code): JsonResponse
    {
        $company = Company::where('corp_code', $corp_code)->firstOrFail();
        DB::table('watchlists')->where('user_id', $request->user()->id)->where('company_id', $company->id)->delete();

        return response()->json(['removed' => true]);
    }
}
