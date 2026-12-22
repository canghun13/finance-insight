<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ComparisonCompaniesController extends Controller
{
    public function __invoke(Request $request)
    {
        $data = Validator::make($request->query(), [
            'codes' => ['required', 'string', 'regex:/\A[0-9]{8}(?:,[0-9]{8}){0,2}\z/'],
        ])->validate();
        $codes = explode(',', $data['codes']);
        $companies = Company::where('is_active', true)->whereIn('corp_code', $codes)
            ->get(['corp_code', 'corp_name', 'stock_code'])->keyBy('corp_code');
        return response()->json(['data' => collect($codes)->unique()->map(fn ($code) => $companies->get($code))->filter()->values()]);
    }
}
