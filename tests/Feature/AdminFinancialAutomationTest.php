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
