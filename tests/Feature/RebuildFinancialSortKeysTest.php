<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\CompactFinancialSortKey;
use App\Services\FinancialSortKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RebuildFinancialSortKeysTest extends TestCase
{
    use RefreshDatabase;

    private function row(string $value): int
    {
        $c = Company::create(['corp_code' => '00000001', 'stock_code' => '005930', 'corp_name' => 'Test', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $snapshot = DB::table('financial_snapshots')->insertGetId(['company_id' => $c->id, 'year' => 2025, 'report' => '11013', 'scope' => 'CFS', 'accounts' => '{}', 'complete' => true, 'collected_at' => now()]);
        $row = ['snapshot_id' => $snapshot, 'year' => 2025, 'quarter' => 1, 'scope' => 'CFS', 'basis' => 'quarter', 'currency' => 'KRW', 'status' => 'available', 'revenue_value' => $value, 'revenue_sort' => FinancialSortKey::fromAmount($value)];
        $id = DB::table('quarterly_screener_values')->insertGetId($row);
        $row['basis'] = 'cumulative';
        DB::table('quarterly_screener_values')->insert($row);
        return $id;
    }

    public function test_dry_run_rebuild_and_idempotent_rerun(): void
    {
        $id = $this->row('120');
        $before = DB::table('quarterly_screener_values')->orderBy('id')->get()->toArray();
        $snapshotBefore = DB::table('financial_snapshots')->first();
        $this->artisan('financials:rebuild-sort-keys', ['--dry-run' => true])->assertSuccessful();
        $this->assertEquals($before, DB::table('quarterly_screener_values')->orderBy('id')->get()->toArray());
        $this->assertEquals($snapshotBefore, DB::table('financial_snapshots')->first());
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'ready', 'format_version' => 1]);
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'ready', 'format_version' => 2]);
        $this->assertDatabaseHas('quarterly_screener_values', ['id' => $id, 'revenue_value' => '120', 'revenue_sort' => CompactFinancialSortKey::fromAmount('120')]);
        $this->getJson('/api/quarterly-screener?year=2025&quarter=1&scope=CFS&basis=quarter&revenue_min=100')->assertOk()->assertJsonPath('data.0.revenue', '120');
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
    }

    public function test_failure_stays_blocked_and_rerun_recovers(): void
    {
        $id = $this->row('invalid');
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'rebuilding', 'format_version' => 1]);
        $this->getJson('/api/quarterly-screener?year=2025&quarter=1&scope=CFS&basis=quarter')->assertStatus(503);
        DB::table('quarterly_screener_values')->update(['revenue_value' => '100']);
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
        $this->assertDatabaseHas('financial_sort_key_state', ['status' => 'ready', 'format_version' => 2]);
    }

    public function test_locks_prevent_transition(): void
    {
        $this->row('1');
        foreach (['dart-financial-screener.lock', 'dart-companies.lock', 'financial-sort-key-transition.lock'] as $name) {
            $lock = fopen(storage_path('framework/cache/'.$name), 'c+');
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            try { $this->artisan('financials:rebuild-sort-keys')->assertFailed(); }
            finally { flock($lock, LOCK_UN); fclose($lock); }
            $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'ready', 'format_version' => 1]);
        }
    }

    public function test_verification_failure_keeps_transition_blocked(): void
    {
        $id = $this->row('100');
        $corrupted = false;
        DB::listen(function ($event) use (&$corrupted, $id) {
            if (! $corrupted && str_contains(strtolower($event->sql), 'update "quarterly_screener_values"')) {
                $corrupted = true;
                DB::table('quarterly_screener_values')->where('id', $id)->update(['revenue_sort' => 'corrupt']);
            }
        });
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->assertTrue($corrupted);
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'rebuilding']);
        $this->getJson('/api/quarterly-screener/export?year=2025&quarter=1&scope=CFS&basis=quarter')->assertStatus(503);
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
    }

    public function test_missing_or_unexpected_rows_prevent_activation(): void
    {
        $id = $this->row('100');
        DB::table('quarterly_screener_values')->where('id', $id)->delete();
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'rebuilding', 'format_version' => 1]);
        DB::table('companies')->update(['is_active' => false]);
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'rebuilding', 'format_version' => 1]);
    }

    public function test_second_batch_failure_leaves_first_batch_and_recovers(): void
    {
        $this->row('100');
        for ($i = 2; $i <= 52; $i++) {
            $company = Company::create(['corp_code' => sprintf('%08d', $i), 'stock_code' => sprintf('%06d', $i), 'corp_name' => 'Test', 'modify_date' => '2025-01-01', 'is_active' => true]);
            $snapshot = DB::table('financial_snapshots')->insertGetId(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'scope' => 'CFS', 'accounts' => '{}', 'complete' => true, 'collected_at' => now()]);
            foreach (['quarter', 'cumulative'] as $basis) DB::table('quarterly_screener_values')->insert(['snapshot_id' => $snapshot, 'year' => 2025, 'quarter' => 1, 'scope' => 'CFS', 'basis' => $basis, 'status' => 'available', 'revenue_value' => $i === 52 ? 'invalid' : '100', 'revenue_sort' => FinancialSortKey::fromAmount('100')]);
        }
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['status' => 'rebuilding', 'format_version' => 1]);
        $this->assertSame(CompactFinancialSortKey::fromAmount('100'), DB::table('quarterly_screener_values')->orderBy('id')->value('revenue_sort'));
        $this->assertSame(FinancialSortKey::fromAmount('100'), DB::table('quarterly_screener_values')->orderByDesc('id')->value('revenue_sort'));
        $this->getJson('/api/quarterly-screener?year=2025&quarter=1&scope=CFS&basis=quarter')->assertStatus(503);
        DB::table('quarterly_screener_values')->where('revenue_value', 'invalid')->update(['revenue_value' => '100']);
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
        $this->assertDatabaseHas('financial_sort_key_state', ['status' => 'ready', 'format_version' => 2]);
    }

    public function test_fourth_quarter_direct_update_is_blocked_before_snapshot_change(): void
    {
        $this->row('100');
        $snapshot = DB::table('financial_snapshots')->first();
        DB::table('financial_sort_key_state')->where('id', 1)->update(['status' => 'rebuilding']);
        try {
            (new \App\Services\RebuildFourthQuarter)->update($snapshot->company_id, $snapshot->year, $snapshot->scope);
            $this->fail('Transition must block the update');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }
        $this->assertEquals($snapshot, DB::table('financial_snapshots')->where('id', $snapshot->id)->first());
    }

    public function test_repair_recreates_missing_rows_from_snapshot_and_preserves_snapshot(): void
    {
        $id = $this->row('100');
        $before = DB::table('financial_snapshots')->first();
        DB::table('quarterly_screener_values')->where('id', $id)->delete();
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->getJson('/api/quarterly-screener?year=2025&quarter=1&scope=CFS&basis=quarter')->assertStatus(503);
        $this->artisan('financials:rebuild-sort-keys', ['--repair' => true])->assertSuccessful();
        $this->assertDatabaseCount('quarterly_screener_values', 2);
        $this->assertEquals($before, DB::table('financial_snapshots')->first());
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'ready', 'format_version' => 2]);
        $this->artisan('financials:rebuild-sort-keys', ['--repair' => true])->assertSuccessful();
        $this->assertDatabaseCount('quarterly_screener_values', 2);
    }

    public function test_repair_removes_orphan_derived_rows_only(): void
    {
        $this->row('100');
        $snapshot = DB::table('financial_snapshots')->first();
        DB::statement('PRAGMA defer_foreign_keys = ON');
        DB::table('quarterly_screener_values')->insert(['snapshot_id' => 999999, 'year' => 2025, 'quarter' => 1, 'scope' => 'CFS', 'basis' => 'quarter', 'status' => 'available']);
        $this->artisan('financials:rebuild-sort-keys')->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'status' => 'rebuilding']);
        $this->artisan('financials:rebuild-sort-keys', ['--repair' => true])->assertSuccessful();
        $this->assertDatabaseMissing('quarterly_screener_values', ['snapshot_id' => 999999]);
        $this->assertEquals($snapshot, DB::table('financial_snapshots')->first());
        $this->assertDatabaseCount('quarterly_screener_values', 2);
    }

    public function test_restores_legacy_format_and_queries_after_compact_transition(): void
    {
        $id = $this->row('120');
        $snapshot = DB::table('financial_snapshots')->first();
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
        $this->artisan('financials:rebuild-sort-keys', ['--format' => '1', '--dry-run' => true])->assertSuccessful();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'format_version' => 2, 'status' => 'ready']);
        $this->artisan('financials:rebuild-sort-keys', ['--format' => '1'])->assertSuccessful();
        $this->assertDatabaseHas('quarterly_screener_values', ['id' => $id, 'revenue_value' => '120', 'revenue_sort' => FinancialSortKey::fromAmount('120')]);
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'format_version' => 1, 'status' => 'ready']);
        $this->assertEquals($snapshot, DB::table('financial_snapshots')->first());
        $this->getJson('/api/quarterly-screener?year=2025&quarter=1&scope=CFS&basis=quarter&revenue_min=100')->assertOk()->assertJsonPath('data.0.revenue', '120');
        $this->artisan('financials:rebuild-sort-keys', ['--format' => '1'])->assertSuccessful();
        $this->artisan('financials:rebuild-sort-keys', ['--format' => '3'])->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'format_version' => 1, 'status' => 'ready']);
    }

    public function test_failed_legacy_restore_stays_blocked_until_retried(): void
    {
        $this->row('100');
        $this->artisan('financials:rebuild-sort-keys')->assertSuccessful();
        DB::table('quarterly_screener_values')->where('basis', 'quarter')->update(['revenue_value' => 'invalid']);
        $this->artisan('financials:rebuild-sort-keys', ['--format' => '1'])->assertFailed();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'format_version' => 2, 'status' => 'rebuilding']);
        $this->getJson('/api/quarterly-screener/export?year=2025&quarter=1&scope=CFS&basis=quarter')->assertStatus(503);
        DB::table('quarterly_screener_values')->where('basis', 'quarter')->update(['revenue_value' => '100']);
        $this->artisan('financials:rebuild-sort-keys', ['--format' => '1'])->assertSuccessful();
        $this->assertDatabaseHas('financial_sort_key_state', ['id' => 1, 'format_version' => 1, 'status' => 'ready']);
    }
}
