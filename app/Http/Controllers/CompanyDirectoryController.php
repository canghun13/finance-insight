<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class CompanyDirectoryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->only(['q', 'sort', 'direction', 'page', 'per_page']);
        if (isset($input['q']) && is_string($input['q'])) {
            $input['q'] = trim($input['q']);
        }
        $params = Validator::make($input, [
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['sometimes', 'required', 'string', 'in:corp_name,stock_code'],
            'direction' => ['sometimes', 'required', 'string', 'in:asc,desc'],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ])->validate();

        $query = Company::query()->where('is_active', true);
        if (($params['q'] ?? '') !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $params['q']);
            $query->where(function ($builder) use ($escaped) {
                $builder->whereRaw("stock_code LIKE ? ESCAPE '!'", [$escaped.'%'])
                    ->orWhereRaw("corp_name LIKE ? ESCAPE '!'", ['%'.$escaped.'%']);
            });
        }
        $sort = $params['sort'] ?? 'corp_name';
        $direction = $params['direction'] ?? 'asc';
        $page = $query->orderBy($sort, $direction)->orderBy('corp_code')
            ->paginate((int) ($params['per_page'] ?? 20), ['corp_code', 'corp_name', 'stock_code'], 'page', (int) ($params['page'] ?? 1));

        return response()->json([
            'data' => $page->items(),
            'pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ]);
    }
}
