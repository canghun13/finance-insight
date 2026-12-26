<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminFinancialAutomationTest extends TestCase
{
    use RefreshDatabase;

    public function test_discovery_resume_is_admin_only_atomic_and_rejects_duplicates(): void
    {
        config()->set('financial_automation.enabled', true);
        $company = \App\Models\Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $scan = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2025-01-01', 'window_end' => '2025-01-02', 'detail_type' => 'A003']);
        $event = DB::table('financial_disclosure_events')->insertGetId(['receipt' => '20250101000001', 'discovery_run_id' => $scan, 'detail_type' => 'A003', 'report_name' => 'fixture', 'received_on' => '2025-01-01']);
        $run = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'report' => '11013', 'status' => 'interrupted', 'target_mode' => 'discovery']);
        DB::table('financial_auto_targets')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'event_id' => $event, 'run_id' => $run, 'status' => 'held']);
        $url = '/api/admin/financial-automation/discovery/'.$run.'/resume';
        $this->patchJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->patchJson($url)->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->patchJson($url)->assertOk();
        $this->patchJson($url)->assertUnprocessable();
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $run, 'status' => 'paused']);
        $this->assertDatabaseHas('financial_auto_targets', ['run_id' => $run, 'status' => 'running']);
        $this->assertDatabaseHas('admin_activities', ['actor_id' => $admin->id, 'target_id' => $run, 'action' => 'financial_discovery_resume']);
        $this->assertSame(1, DB::table('admin_activities')->where('action', 'financial_discovery_resume')->count());
    }

    public function test_discovery_summary_requires_administrator_and_exposes_empty_state(): void
    {
        $this->getJson('/api/admin/financial-automation')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/admin/financial-automation')->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->getJson('/api/admin/financial-automation')->assertOk()
            ->assertJsonCount(0, 'discovery.runs')->assertJsonCount(0, 'discovery.events')->assertJsonCount(0, 'discovery.targets');
    }

    public function test_receipt_lookup_is_admin_only_validated_and_finds_events_outside_recent_list(): void
    {
        $company = \App\Models\Company::create(['corp_code' => '12345678', 'stock_code' => '123456', 'corp_name' => 'Fixture', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $scan = DB::table('financial_discovery_runs')->insertGetId(['window_start' => '2025-04-01', 'window_end' => '2025-04-07', 'detail_type' => 'A003']);
        $event = DB::table('financial_disclosure_events')->insertGetId(['receipt' => '20250403000001', 'discovery_run_id' => $scan, 'company_id' => $company->id, 'corp_code' => '12345678', 'detail_type' => 'A003', 'report_name' => '분기보고서 (2025.03)', 'received_on' => '2025-04-03', 'year' => 2025, 'report' => '11013', 'status' => 'candidate']);
        $run = DB::table('financial_sync_runs')->insertGetId(['year' => 2025, 'report' => '11013', 'status' => 'completed', 'target_mode' => 'discovery', 'processed' => 1, 'target_limit' => 1]);
        DB::table('financial_auto_targets')->insert(['company_id' => $company->id, 'year' => 2025, 'report' => '11013', 'event_id' => $event, 'run_id' => $run, 'status' => 'completed']);
        for ($i = 2; $i <= 22; $i++) DB::table('financial_disclosure_events')->insert(['receipt' => sprintf('20250403%06d', $i), 'discovery_run_id' => $scan, 'detail_type' => 'A003', 'report_name' => 'Fixture', 'received_on' => '2025-04-03', 'status' => 'held', 'reason' => 'company_missing']);
        $url = '/api/admin/financial-automation/event?receipt=20250403000001';
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson('/api/admin/financial-automation')->assertJsonCount(20, 'discovery.events')->assertJsonMissing(['receipt' => '20250403000001']);
        $this->getJson($url)->assertOk()->assertJsonPath('event.receipt', '20250403000001')->assertJsonPath('event.status', 'candidate')->assertJsonPath('target.status', 'completed')->assertJsonPath('target.run_status', 'completed')->assertJsonPath('target.processed', 1);
        $this->getJson('/api/admin/financial-automation/event?receipt=bad')->assertUnprocessable();
        $this->getJson('/api/admin/financial-automation/event?receipt=20250403999999')->assertNotFound();
        $this->getJson('/api/admin/financial-automation/event?receipt=20250403000002')->assertOk()->assertJsonPath('event.reason', 'company_missing')->assertJsonPath('target', null);
    }

    public function test_admin_summary_remains_available_before_discovery_migrations(): void
    {
        \Illuminate\Support\Facades\Schema::drop('financial_auto_targets');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin)->getJson('/api/admin/financial-automation')->assertOk()->assertJsonPath('discovery', null);
    }

    public function test_admin_registration_control_and_audit_do_not_collect(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $this->getJson('/api/admin/financial-automation')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson('/api/admin/financial-automation', [])->assertForbidden();
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);
        $this->postJson('/api/admin/financial-automation', ['year' => 2025, 'report' => 'wrong', 'krx_listed_only' => false])->assertUnprocessable();
        $payload = ['year' => 2025, 'report' => '11013', 'krx_listed_only' => true];
        $this->postJson('/api/admin/financial-automation', $payload)->assertOk();
        $this->postJson('/api/admin/financial-automation', $payload)->assertUnprocessable();
        $id = DB::table('financial_automation_jobs')->value('id');
        $this->getJson('/api/admin/financial-automation?year=2025&report=11013&status=ready')->assertOk()->assertJsonPath('jobs.total', 1)->assertJsonPath('schedule', 'unknown');
        $this->getJson('/api/admin/financial-automation/'.$id)->assertOk()->assertJsonPath('job.id', $id);
        $this->patchJson('/api/admin/financial-automation/'.$id, ['action' => 'pause'])->assertOk();
        $this->patchJson('/api/admin/financial-automation/'.$id, ['action' => 'resume'])->assertOk();
        foreach (['financial_register', 'financial_pause', 'financial_resume'] as $action) $this->assertDatabaseHas('admin_activities', ['actor_id' => $admin->id, 'target_id' => $id, 'action' => $action]);
        $this->assertDatabaseCount('financial_sync_runs', 0);
        Http::assertNothingSent();
    }

    public function test_completed_run_cannot_be_registered_or_resumed(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $run = DB::table('financial_sync_runs')->insertGetId(['year' => 2026, 'report' => '11013', 'status' => 'completed', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->postJson('/api/admin/financial-automation', ['year' => 2026, 'report' => '11013', 'krx_listed_only' => false])->assertUnprocessable();
        $job = DB::table('financial_automation_jobs')->insertGetId(['year' => 2026, 'report' => '11013', 'status' => 'failed', 'run_id' => $run, 'created_at' => now(), 'updated_at' => now()]);
        $this->patchJson('/api/admin/financial-automation/'.$job, ['action' => 'resume'])->assertUnprocessable();
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $run, 'status' => 'completed']);
        $this->assertDatabaseCount('admin_activities', 0);
    }
}
