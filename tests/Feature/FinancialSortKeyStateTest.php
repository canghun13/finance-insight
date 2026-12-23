<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use App\Services\FinancialSortKeyContext;
use App\Services\FinancialSortKey;
use App\Services\CompactFinancialSortKey;
use Illuminate\Support\Facades\Schema;

class FinancialSortKeyStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_state_is_legacy_and_ready(): void
    {
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'format_version' => 1, 'status' => 'ready']);
        $this->assertSame(1, DB::table('financial_sort_key_state')->count());
    }

    public function test_format_selection_and_missing_table_legacy_compatibility(): void
    {
        $this->assertSame(FinancialSortKey::fromScaled('100'), (new FinancialSortKeyContext)->scaled('100'));
        DB::table('financial_sort_key_state')->where('id', 1)->update(['format_version' => 2]);
        $this->assertSame(CompactFinancialSortKey::fromScaled('100'), (new FinancialSortKeyContext)->scaled('100'));
        Schema::drop('financial_sort_key_state');
        $this->assertSame(FinancialSortKey::fromScaled('100'), (new FinancialSortKeyContext)->scaled('100'));
    }

    public function test_transition_and_unknown_format_block_list_and_export(): void
    {
        foreach ([['status' => 'rebuilding', 'format_version' => 1], ['status' => 'ready', 'format_version' => 3]] as $state) {
            DB::table('financial_sort_key_state')->where('id', 1)->update($state);
            foreach (['/api/quarterly-screener', '/api/quarterly-screener/export'] as $path) {
                $this->getJson($path.'?year=2025&quarter=1&scope=CFS&basis=quarter')->assertStatus(503)->assertJsonPath('message', '재무 스크리너 점검 중입니다. 잠시 후 다시 이용해 주세요.');
            }
        }
    }

    public function test_shared_lock_prevents_transition_until_context_is_released(): void
    {
        $context = new FinancialSortKeyContext();
        $exclusive = fopen(storage_path('framework/cache/financial-sort-key-transition.lock'), 'c+');
        try {
            $this->assertFalse(flock($exclusive, LOCK_EX | LOCK_NB));
            unset($context);
            $this->assertTrue(flock($exclusive, LOCK_EX | LOCK_NB));
        } finally { flock($exclusive, LOCK_UN); fclose($exclusive); }
    }

}
