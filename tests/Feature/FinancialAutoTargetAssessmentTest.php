<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\DartReadService;
use App\Services\FinancialAutoTargetAssessment;
use App\Services\FinancialDisclosureClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinancialAutoTargetAssessmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_reassessment_can_exclude_its_own_run_but_not_another_conflict(): void
    {
        $company = Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        $id = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'report' => '11013', 'status' => 'running', 'target_mode' => 'discovery']);
        $service = app(FinancialAutoTargetAssessment::class);
        $this->assertNull($service->reason($company, 2025, '11013', $id));
        DB::table('financial_sync_runs')->insert(['year' => 2025, 'report' => '11013', 'status' => 'paused', 'target_mode' => 'standard']);
        $this->assertSame('manual_conflict', $service->reason($company, 2025, '11013', $id));
    }

    public function test_missing_fiscal_information_and_manual_conflict_are_reassessed(): void
    {
        $company = Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        $run = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2027-01-01', 'window_end' => '2027-01-02', 'detail_type' => 'A003']);
        $event = DB::table('financial_disclosure_events')->insertGetId(['receipt' => '20270101000001', 'discovery_run_id' => $run, 'company_id' => $company->id, 'corp_code' => '12345678', 'detail_type' => 'A003', 'report_name' => '분기보고서 (2026.03)', 'received_on' => '2027-01-01']);
        $service = app(FinancialAutoTargetAssessment::class);
        $assess = fn () => DB::transaction(fn () => $service->assess($event, app(DartReadService::class), app(FinancialDisclosureClassifier::class)));
        $assess();
        $this->assertDatabaseHas('financial_disclosure_events', ['id' => $event, 'reason' => 'fiscal_period_unknown']);
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $observation = DB::table('financial_fiscal_observations')->insertGetId(['corp_code' => '12345678', 'closing_month' => 12, 'source' => 'dart_company', 'observed_at' => now()]);
        DB::table('financial_fiscal_reviews')->insert(['event_id' => $event, 'status' => 'verified', 'observation_id' => $observation, 'verified_at' => now(), 'period_source' => 'dart_multi_accounts', 'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'evidence_receipt' => '20270101000001']);
        config()->set('financial_automation.discovery_enabled', true);
        config()->set('financial_automation.min_filesystem_free_bytes', 1);
        config()->set('financial_automation.max_database_bytes', PHP_INT_MAX);
        config()->set('financial_automation.max_memory_bytes', PHP_INT_MAX);
        $this->mock(\App\Services\FinancialAutomationStorageGuard::class, fn ($mock) => $mock->shouldReceive('check')->andReturnNull());
        $manual = DB::table('financial_automation_jobs')->insertGetId(['year' => 2026, 'report' => '11013', 'status' => 'paused']);
        $this->artisan('dart:reassess-financial-events')->assertSuccessful();
        $this->artisan('dart:reassess-financial-events')->assertSuccessful();
        $this->assertDatabaseCount('financial_auto_targets', 1);
        $this->assertDatabaseHas('financial_auto_targets', ['company_id' => $company->id, 'status' => 'held', 'reason' => 'manual_conflict']);
        DB::table('financial_automation_jobs')->where('id', $manual)->update(['status' => 'completed']);
        $this->artisan('dart:reassess-financial-events')->assertSuccessful();
        $this->assertDatabaseHas('financial_auto_targets', ['company_id' => $company->id, 'status' => 'ready', 'reason' => null]);
        DB::table('financial_disclosure_events')->where('id', $event)->update(['remarks' => '철']);
        $assess();
        $this->assertDatabaseHas('financial_auto_targets', ['company_id' => $company->id, 'status' => 'held', 'reason' => 'withdrawn']);
    }

    public function test_complete_and_incomplete_snapshots_are_not_automatically_recollected(): void
    {
        $company = Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        $service = app(FinancialAutoTargetAssessment::class);
        foreach (['CFS', 'OFS'] as $scope) DB::table('financial_snapshots')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'scope' => $scope, 'receipt' => '20250301000001', 'accounts' => '{}', 'complete' => true, 'collected_at' => now()]);
        $this->assertSame('already_collected', $service->reason($company, 2025, '11013'));
        DB::table('financial_snapshots')->where('scope', 'OFS')->update(['complete' => false]);
        $this->assertSame('incomplete', $service->reason($company, 2025, '11013'));
    }

    public function test_normal_missing_scope_is_held_and_transaction_rolls_back(): void
    {
        $company = Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
        $run = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'report' => '11013', 'status' => 'completed']);
        DB::table('financial_sync_failures')->insert(['run_id' => $run, 'company_id' => $company->id, 'scope' => 'OFS', 'reason' => 'missing']);
        $this->assertSame('normal_missing', app(FinancialAutoTargetAssessment::class)->reason($company, 2025, '11013'));
        $discovery = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2025-01-01', 'window_end' => '2025-01-02', 'detail_type' => 'A003']);
        $event = DB::table('financial_disclosure_events')->insertGetId(['receipt' => '20250101000001', 'discovery_run_id' => $discovery, 'corp_code' => '12345678', 'detail_type' => 'A003', 'report_name' => '분기보고서 (2025.03)', 'received_on' => '2025-01-01']);
        $observation = DB::table('financial_fiscal_observations')->insertGetId(['corp_code' => '12345678', 'closing_month' => 12, 'source' => 'dart_company', 'observed_at' => now()]);
        DB::table('financial_fiscal_reviews')->insert(['event_id' => $event, 'status' => 'verified', 'observation_id' => $observation, 'verified_at' => now(), 'period_source' => 'dart_multi_accounts', 'period_start' => '2025-01-01', 'period_end' => '2025-03-31', 'evidence_receipt' => '20250101000001']);
        try {
            DB::transaction(function () use ($event) {
                app(FinancialAutoTargetAssessment::class)->assess($event, app(DartReadService::class), app(FinancialDisclosureClassifier::class));
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException $e) { $this->assertSame('rollback', $e->getMessage()); }
        $this->assertDatabaseCount('financial_auto_targets', 0);
        $this->assertDatabaseHas('financial_disclosure_events', ['id' => $event, 'status' => 'held', 'year' => null]);
    }
}
