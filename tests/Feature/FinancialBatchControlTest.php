<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FinancialBatchControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.dart.key', 'test-key');
        Http::preventStrayRequests();
        Http::fake(fn () => Http::response(['status' => '013']));
    }

    private function companies(int $count): void
    {
        for ($i = 1; $i <= $count; $i++) Company::create(['corp_code' => sprintf('%08d', $i), 'stock_code' => sprintf('%06d', $i), 'corp_name' => 'Company', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true]);
    }

    public function test_pause_resume_and_last_batch_completion(): void
    {
        $this->companies(201);
        $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--krx-listed' => true, '--limit' => 201, '--max-batches' => 1])->assertSuccessful();
        $run = DB::table('financial_sync_runs')->first();
        $this->assertSame('paused', $run->status);
        $this->assertSame(100, (int) $run->processed);
        $this->assertSame(200, (int) $run->missing);
        $this->artisan('dart:sync-financials', ['--resume' => $run->id, '--max-batches' => 1])->assertSuccessful();
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $run->id, 'status' => 'paused', 'processed' => 200, 'missing' => 400]);
        $this->artisan('dart:sync-financials', ['--resume' => $run->id, '--max-batches' => 1])->assertSuccessful();
        $this->assertDatabaseHas('financial_sync_runs', ['id' => $run->id, 'status' => 'completed', 'processed' => 201, 'missing' => 402]);
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => $request['corp_code'] === '00000201');
    }

    public function test_invalid_batch_limits_and_multiple_years_are_rejected(): void
    {
        foreach (['0', '-1', 'abc', '100001'] as $value) $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--max-batches' => $value])->assertFailed();
        $this->artisan('dart:sync-financials', ['--year' => ['2025', '2024'], '--max-batches' => 1])->assertFailed();
        $this->artisan('dart:sync-financials', ['--max-batches' => 1])->assertFailed();
        $this->assertDatabaseCount('financial_sync_runs', 0);
        Http::assertNothingSent();
    }

    public function test_exact_last_batch_completes_without_pause(): void
    {
        $this->companies(100);
        $this->artisan('dart:sync-financials', ['--year' => ['2025'], '--max-batches' => 1])->assertSuccessful();
        $this->assertDatabaseHas('financial_sync_runs', ['status' => 'completed', 'processed' => 100]);
    }
}
