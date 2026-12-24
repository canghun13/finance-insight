<?php

namespace App\Http\Controllers;

use App\Services\DartReadException;
use App\Services\DartReadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class WatchlistDisclosureController extends Controller
{
    private const SCAN_PAGES = 10;
    private const PAGE_SIZE = 20;

    public function index(Request $request, DartReadService $dart): JsonResponse
    {
        $input = Validator::make($request->query(), [
            'corp_code' => ['sometimes', 'required', 'string', 'regex:/\A[0-9]{8}\z/'],
            'type' => ['sometimes', 'required', 'string', 'in:A,B,C,D,E,F,G,H,I,J'],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:10'],
            'group' => ['sometimes', 'required', 'regex:/\A(?:ungrouped|[1-9][0-9]*)\z/'],
        ])->validate();
        if (isset($input['group']) && $input['group'] !== 'ungrouped' && ! DB::table('watchlist_groups')->where('user_id', $request->user()->id)->where('id', $input['group'])->exists()) abort(404);
        $query = DB::table('watchlists')->join('companies', 'companies.id', '=', 'watchlists.company_id')
            ->where('watchlists.user_id', $request->user()->id);
        if (isset($input['group'])) {
            if ($input['group'] === 'ungrouped') $query->whereNull('watchlists.group_id');
            else $query->where('watchlists.group_id', $input['group']);
        }
        $companies = $query->orderBy('companies.corp_code')
            ->get(['companies.id', 'companies.corp_code', 'companies.corp_name', 'companies.stock_code', 'companies.is_active'])->keyBy('corp_code');
        if (isset($input['corp_code']) && ! $companies->has($input['corp_code'])) abort(404);
        $page = (int) ($input['page'] ?? 1);
        $end = now('Asia/Seoul')->startOfDay(); $start = $end->copy()->subDays(29);
        $meta = ['start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'scanned_pages' => 0,
            'scan_limit' => self::SCAN_PAGES, 'truncated' => false, 'partial' => false, 'stale' => false, 'watchlist_empty' => $companies->isEmpty()];
        if ($companies->isEmpty()) return response()->json(['data' => [], 'pagination' => ['page' => $page, 'per_page' => self::PAGE_SIZE, 'total' => 0, 'last_page' => 1], 'meta' => $meta]);

        $items = []; $seen = []; $firstError = null;
        $queue = [];
        foreach (isset($input['corp_code']) ? [$input['corp_code']] : $companies->keys() as $code) $queue[] = [$code, 1];
        $offset = 0;
        while ($offset < count($queue) && $offset < self::SCAN_PAGES) {
            [$target, $upstream] = $queue[$offset++];
            $params = ['bgn_de' => $start->format('Ymd'), 'end_de' => $end->format('Ymd'), 'last_reprt_at' => 'N', 'sort' => 'date', 'sort_mth' => 'desc', 'page_no' => (string) $upstream, 'page_count' => '20'];
            $params['corp_code'] = $target;
            if (isset($input['type'])) $params['pblntf_ty'] = $input['type'];
            try { $result = $dart->disclosures($params); }
            catch (DartReadException $exception) {
                $firstError ??= $exception;
                $meta['partial'] = true;
                continue;
            }
            $meta['scanned_pages']++;
            $meta['stale'] = $meta['stale'] || $result['meta']['stale'];
            $upstreamPages = (int) ($result['data']['pagination']['total_page'] ?? 0);
            foreach ($result['data']['items'] ?? [] as $item) {
                $code = $item['corp_code']; $receipt = $item['rcept_no'];
                if (! is_string($code) || $code !== $target || ! $companies->has($code) || isset($seen[$receipt])) continue;
                $seen[$receipt] = true;
                $company = $companies[$code];
                $items[] = $item + ['company_id' => $company->id, 'company_active' => (bool) $company->is_active];
            }
            if ($upstream < $upstreamPages) $queue[] = [$target, $upstream + 1];
        }
        if ($meta['scanned_pages'] === 0 && $firstError) return response()->json(['error' => ['code' => $firstError->reason]], $firstError->httpStatus);
        $meta['truncated'] = $offset < count($queue);
        usort($items, fn ($a, $b) => strcmp($b['rcept_dt'], $a['rcept_dt']) ?: strcmp($b['rcept_no'], $a['rcept_no']));
        $total = count($items);
        $selected = array_slice($items, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $read = DB::table('disclosure_reads')->where('user_id', $request->user()->id)
            ->whereIn('rcept_no', array_column($selected, 'rcept_no'))->get(['company_id', 'rcept_no']);
        $readKeys = [];
        foreach ($read as $row) $readKeys[$row->company_id.':'.$row->rcept_no] = true;
        $newSince = $end->copy()->subDays(6)->format('Ymd');
        foreach ($selected as &$item) {
            $item['is_read'] = isset($readKeys[$item['company_id'].':'.$item['rcept_no']]);
            $item['is_new'] = ! $item['is_read'] && $item['rcept_dt'] >= $newSince && $item['rcept_dt'] <= $end->format('Ymd');
            $item['read_token'] = Crypt::encryptString(json_encode(['user' => $request->user()->id, 'company' => $item['corp_code'], 'receipt' => $item['rcept_no'], 'expires' => now()->addMinutes(30)->timestamp], JSON_THROW_ON_ERROR));
            unset($item['company_id']);
        }
        unset($item);
        return response()->json(['data' => $selected, 'pagination' => ['page' => $page, 'per_page' => self::PAGE_SIZE, 'total' => $total, 'last_page' => max(1, (int) ceil($total / self::PAGE_SIZE))], 'meta' => $meta]);
    }

    public function read(Request $request, string $corp_code, string $rcept_no): JsonResponse
    {
        $company = DB::table('watchlists')->join('companies', 'companies.id', '=', 'watchlists.company_id')
            ->where('watchlists.user_id', $request->user()->id)->where('companies.corp_code', $corp_code)->first(['companies.id']);
        if (! $company) abort(404);
        $data = Validator::make($request->all(), ['token' => ['required', 'string', 'max:2048']])->validate();
        try { $proof = json_decode(Crypt::decryptString($data['token']), true, 16, JSON_THROW_ON_ERROR); }
        catch (DecryptException|\JsonException $exception) { abort(422, '공시 정보를 다시 확인해 주세요.'); }
        if (! is_array($proof) || ($proof['user'] ?? null) !== $request->user()->id || ($proof['company'] ?? null) !== $corp_code || ($proof['receipt'] ?? null) !== $rcept_no || ! is_int($proof['expires'] ?? null) || $proof['expires'] < now()->timestamp) abort(422, '공시 정보를 다시 확인해 주세요.');
        DB::table('disclosure_reads')->insertOrIgnore(['user_id' => $request->user()->id, 'company_id' => $company->id, 'rcept_no' => $rcept_no, 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['is_read' => true]);
    }
}
