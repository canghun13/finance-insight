<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Hold a shared transition lock for the entire read or index update. */
final class FinancialSortKeyContext
{
    private $lock;
    private int $version;

    public function __construct()
    {
        $this->lock = fopen(storage_path('framework/cache/financial-sort-key-transition.lock'), 'c+');
        if (! $this->lock || ! flock($this->lock, LOCK_SH | LOCK_NB)) abort(503, '재무 스크리너 점검 중입니다. 잠시 후 다시 이용해 주세요.');
        if (! Schema::hasTable('financial_sort_key_state')) { $this->version = 1; return; }
        $state = DB::table('financial_sort_key_state')->where('id', 1)->first();
        if (! $state || $state->status !== 'ready' || ! in_array((int) $state->format_version, [1, 2], true)) abort(503, '재무 스크리너 점검 중입니다. 잠시 후 다시 이용해 주세요.');
        $this->version = (int) $state->format_version;
    }

    public function amount(?string $value): ?string
    {
        return $this->version === 1 ? FinancialSortKey::fromAmount($value) : CompactFinancialSortKey::fromAmount($value);
    }

    public function scaled(?string $value): ?string
    {
        return $this->version === 1 ? FinancialSortKey::fromScaled($value) : CompactFinancialSortKey::fromScaled($value);
    }

    public function __destruct()
    {
        if (is_resource($this->lock)) { flock($this->lock, LOCK_UN); fclose($this->lock); }
    }
}
