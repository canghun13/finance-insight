<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancialDiscoverySchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_unique_targets_events_and_manual_history_are_preserved(): void
    {
        $company = Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $run = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2025-01-01', 'window_end' => '2025-01-02', 'detail_type' => 'A003', 'created_at' => now(), 'updated_at' => now()]);
        $event = DB::table('financial_disclosure_events')->insertGetId(['receipt' => '20250101000001', 'discovery_run_id' => $run, 'company_id' => $company->id, 'detail_type' => 'A003', 'report_name' => 'fixture', 'received_on' => '2025-01-01', 'created_at' => now(), 'updated_at' => now()]);
        $target = ['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'event_id' => $event, 'created_at' => now(), 'updated_at' => now()];
        DB::table('financial_auto_targets')->insert($target);
        DB::table('financial_automation_jobs')->insert(['year' => 2025, 'report' => '11013', 'status' => 'paused', 'created_at' => now(), 'updated_at' => now()]);
        try { DB::table('financial_auto_targets')->insert($target); $this->fail('Duplicate target was accepted'); } catch (QueryException $exception) { $this->assertDatabaseCount('financial_auto_targets', 1); }
        try { DB::table('financial_disclosure_events')->insert(['receipt' => '20250101000001', 'discovery_run_id' => $run, 'detail_type' => 'A003', 'report_name' => 'fixture', 'received_on' => '2025-01-01']); $this->fail('Duplicate receipt was accepted'); } catch (QueryException $exception) { $this->assertDatabaseCount('financial_disclosure_events', 1); }
        $this->assertDatabaseHas('financial_automation_jobs', ['year' => 2025, 'report' => '11013', 'status' => 'paused']);
    }

    public function test_discovery_page_and_cursor_roll_back_together(): void
    {
        $run = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2025-01-01', 'window_end' => '2025-01-02', 'detail_type' => 'A003']);
        DB::table('financial_discovery_cursors')->insert(['detail_type' => 'A003', 'active_run_id' => $run]);
        try {
            DB::transaction(function () use ($run) {
                DB::table('financial_disclosure_events')->insert(['receipt' => '20250101000001', 'discovery_run_id' => $run, 'detail_type' => 'A003', 'report_name' => 'fixture', 'received_on' => '2025-01-01']);
                DB::table('financial_discovery_runs')->where('id', $run)->update(['next_page' => 2]);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $exception) { $this->assertSame('rollback', $exception->getMessage()); }
        $this->assertDatabaseCount('financial_disclosure_events', 0);
        $this->assertDatabaseHas('financial_discovery_runs', ['id' => $run, 'next_page' => 1]);
        $this->assertDatabaseHas('financial_discovery_cursors', ['detail_type' => 'A003', 'active_run_id' => $run]);
    }
}
