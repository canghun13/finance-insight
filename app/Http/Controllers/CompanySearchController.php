<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CompanySearchController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $query = $request->query('q');
        if (is_string($query)) {
            $query = trim($query);
        }

        Validator::make(['q' => $query], ['q' => ['required', 'string', 'max:100']])->validate();

        // An explicit escape character behaves consistently on SQLite and MariaDB,
        // including when the search itself contains backslashes.
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
        $prefix = $escaped.'%';
        $contains = '%'.$escaped.'%';

        $companies = Company::query()
            ->select(['corp_code', 'corp_name', 'stock_code'])
            ->where('is_active', true)
            ->where(function ($builder) use ($prefix, $contains) {
                $builder->whereRaw("stock_code LIKE ? ESCAPE '!'", [$prefix])
                    ->orWhereRaw("corp_name LIKE ? ESCAPE '!'", [$contains]);
            })
            ->orderByRaw("CASE WHEN stock_code = ? THEN 1 WHEN corp_name = ? THEN 2 WHEN stock_code LIKE ? ESCAPE '!' THEN 3 WHEN corp_name LIKE ? ESCAPE '!' THEN 4 ELSE 5 END", [$query, $query, $prefix, $prefix])
            ->orderBy('corp_name')
            ->orderBy('stock_code')
            ->orderBy('corp_code')
            ->limit(20)
            ->get();

        return response()->json(['data' => $companies]);
    }
}
