<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancialSortKeyColumnMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_sqlite_preserves_sort_columns_and_indexes(): void
    {
        $columns = collect(DB::select('PRAGMA table_info(quarterly_screener_values)'))->keyBy('name');
        $this->assertTrue($columns->has('revenue_sort'));
        $indexes = collect(DB::select('PRAGMA index_list(quarterly_screener_values)'))->pluck('name');
        $this->assertTrue($indexes->contains('qsv_revenue_idx'));
    }
}
