<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Services\OpenDartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use ZipArchive;

class SyncDartCompaniesTest extends TestCase
{
    use RefreshDatabase;

    private string $responseBody = '';

    private int $responseStatus = 200;

    private bool $connectionFails = false;

    private int $requestCount = 0;

    public function test_resource_failure_before_commit_rolls_back_and_cleans_up(): void
    {
        $company = Company::create(['corp_code' => '00000001', 'stock_code' => '005930', 'corp_name' => 'Before', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $this->respondWithXml('<result>'.$this->row('00000001', '005930', 'After').'</result>');
        try {
            app(OpenDartService::class)->syncCompanies(function () use ($company) {
                if (Company::find($company->id)->corp_name === 'After') throw new \RuntimeException('memory_limit');
            });
            $this->fail('Expected resource failure.');
        } catch (\App\Services\DartSyncException $exception) {
            $this->assertDatabaseHas('companies', ['id' => $company->id, 'corp_name' => 'Before', 'is_active' => true]);
        }
        $lock = fopen(storage_path('framework/cache/dart-companies.lock'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.dart.key', 'test-secret-key');
        config()->set('services.dart.minimum_companies', 1);
        config()->set('services.dart.minimum_previous_ratio', 0.5);
        Http::preventStrayRequests();
        Http::fake(function () {
            $this->requestCount++;
            if ($this->connectionFails) {
                throw new ConnectionException('test-secret-key private-connection');
            }

            return Http::response($this->responseBody, $this->responseStatus);
        });
    }

    public function test_it_imports_listed_companies_and_updates_without_duplicates(): void
    {
        $this->respondWithXml('<result>'.$this->row('00000001', '005930', 'Old name').$this->row('00000002', '', 'Unlisted').'</result>');
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $company = Company::firstOrFail();
        $this->assertSame('00000001', $company->corp_code);
        $this->assertSame('005930', $company->stock_code);
        $this->assertSame(1, Company::count());
        $createdAt = $company->created_at->toDateTimeString();

        $this->respondWithXml('<result>'.$this->row('00000001', '005930', 'New name').$this->row('00000003', '000001', 'Another').'</result>');
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $this->assertSame(2, Company::count());
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'corp_name' => 'New name', 'is_active' => true, 'created_at' => $createdAt]);

        $this->respondWithXml('<result>'.$this->row('00000003', '000001', 'Another').'</result>');
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'is_active' => false]);
        $this->assertDatabaseHas('companies', ['corp_code' => '00000003', 'stock_code' => '000001', 'is_active' => true]);
    }

    public function test_it_preserves_alphanumeric_stock_codes_and_skips_empty_codes(): void
    {
        $this->respondWithXml('<result>'
            .$this->row('00000001', '005930', 'Numeric')
            .$this->row('00000002', '0000A0', 'Uppercase')
            .$this->row('00000003', '00a001', 'Lowercase')
            .$this->row('00000004', '', 'Unlisted')
            .$this->row('00000005', '   ', 'Unlisted with whitespace')
            .'</result>');

        $this->artisan('dart:sync-companies')->assertSuccessful();

        $this->assertSame('005930', Company::where('corp_code', '00000001')->firstOrFail()->stock_code);
        $this->assertSame('0000A0', Company::where('corp_code', '00000002')->firstOrFail()->stock_code);
        $this->assertSame('00a001', Company::where('corp_code', '00000003')->firstOrFail()->stock_code);
        $this->assertSame(3, Company::count());
        $this->assertDatabaseMissing('companies', ['corp_code' => '00000004']);
        $this->assertDatabaseMissing('companies', ['corp_code' => '00000005']);
    }

    public function test_stock_code_change_clears_stale_krx_listing_status(): void
    {
        $company = Company::create(['corp_code' => '00000001', 'stock_code' => '005930', 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true, 'is_krx_listed' => true, 'krx_market' => 'KOSPI']);
        $this->respondWithXml('<result>'.$this->row('00000001', '0159M0', 'Updated').'</result>');
        $this->artisan('dart:sync-companies')->assertSuccessful();
        $this->assertDatabaseHas('companies', ['id' => $company->id, 'stock_code' => '0159M0', 'is_krx_listed' => false, 'krx_market' => null]);
    }

    public function test_invalid_stock_codes_report_the_reason_and_roll_back_changes(): void
    {
        Company::create(['corp_code' => '99999999', 'stock_code' => '000001', 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true]);

        foreach (['00001', '0000001', '00-001', '00 001', '00가001'] as $invalidCode) {
            $xml = '<result>';
            for ($i = 1; $i <= 100; $i++) {
                $xml .= $this->row(sprintf('%08d', $i), sprintf('%06d', $i), 'Company');
            }
            $xml .= $this->row('88888888', $invalidCode, 'Invalid').'</result>';
            $this->respondWithXml($xml);

            $this->artisan('dart:sync-companies')
                ->expectsOutputToContain('stage=xml, reason=stock_code_invalid')
                ->assertFailed();
            $this->assertSame(1, Company::count());
            $this->assertDatabaseHas('companies', ['corp_code' => '99999999', 'corp_name' => 'Existing', 'is_active' => true]);
        }
    }

    public function test_a_late_invalid_row_rolls_back_already_flushed_batches(): void
    {
        Company::create(['corp_code' => '99999999', 'stock_code' => '000001', 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $xml = '<result>';
        for ($i = 1; $i <= 301; $i++) {
            $xml .= $this->row(sprintf('%08d', $i), sprintf('%06d', $i), 'Company');
        }
        $xml .= $this->row('bad-code', '123456', 'Invalid').'</result>';
        $this->respondWithXml($xml);

        $this->artisan('dart:sync-companies')->assertFailed();
        $this->assertSame(1, Company::count());
        $this->assertDatabaseHas('companies', ['corp_code' => '99999999', 'corp_name' => 'Existing', 'is_active' => true]);
    }

    public function test_small_or_empty_results_do_not_deactivate_existing_companies(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            Company::create(['corp_code' => sprintf('%08d', $i), 'stock_code' => sprintf('%06d', $i), 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true]);
        }
        foreach (['<result></result>', '<result>'.$this->row('00000001', '000001', 'Changed').'</result>'] as $xml) {
            $this->respondWithXml($xml);
            $this->artisan('dart:sync-companies')->assertFailed();
            $this->assertSame(4, Company::where('is_active', true)->count());
            $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'corp_name' => 'Existing']);
        }
    }

    public function test_bad_responses_and_malformed_xml_preserve_data_and_hide_the_key(): void
    {
        Company::create(['corp_code' => '00000001', 'stock_code' => '005930', 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true]);
        foreach (['<result><status>013</status><message>API error</message></result>', 'broken zip'] as $body) {
            $this->responseBody = $body;
            $this->artisan('dart:sync-companies')->expectsOutputToContain('failed')->doesntExpectOutputToContain('test-secret-key')->assertFailed();
        }
        $this->respondWithXml('<result>'.$this->row('00000001', '005930', 'Changed'));
        $this->artisan('dart:sync-companies')->assertFailed();
        $this->assertSame(1, Company::count());
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'corp_name' => 'Existing', 'is_active' => true]);
    }

    public function test_duplicate_codes_and_an_existing_lock_stop_the_import(): void
    {
        $row = $this->row('00000001', '005930', 'Company');
        $this->respondWithXml('<result>'.$row.$row.'</result>');
        $this->artisan('dart:sync-companies')->assertFailed();
        $this->assertSame(0, Company::count());

        $lock = fopen(storage_path('framework/cache/dart-companies.lock'), 'c');
        $this->assertIsResource($lock);
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->artisan('dart:sync-companies')->assertFailed();
            $this->assertSame(0, Company::count());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_api_error_status_is_reported_without_response_secrets(): void
    {
        Log::spy();
        Company::create(['corp_code' => '00000001', 'stock_code' => '005930', 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $this->responseBody = '<result><status>013</status><message>test-secret-key private-response</message></result>';

        $this->artisan('dart:sync-companies')
            ->expectsOutputToContain('stage=archive, reason=api_error, status=013')
            ->doesntExpectOutputToContain('test-secret-key')
            ->doesntExpectOutputToContain('private-response')
            ->assertFailed();

        Log::shouldHaveReceived('error')->once()->with('Open DART company synchronization failed.', [
            'stage' => 'archive', 'reason' => 'api_error', 'status' => '013',
        ]);
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'is_active' => true]);
    }

    public function test_http_failure_reports_only_the_status(): void
    {
        Log::spy();
        $this->responseStatus = 403;
        $this->responseBody = 'test-secret-key private-response';

        $this->artisan('dart:sync-companies')
            ->expectsOutputToContain('stage=download, reason=http_error, status=403')
            ->doesntExpectOutputToContain('test-secret-key')
            ->doesntExpectOutputToContain('private-response')
            ->assertFailed();

        Log::shouldHaveReceived('error')->once()->with('Open DART company synchronization failed.', [
            'stage' => 'download', 'reason' => 'http_error', 'status' => '403',
        ]);
    }

    public function test_invalid_company_data_is_diagnosed_and_rolled_back(): void
    {
        Log::spy();
        Company::create(['corp_code' => '00000001', 'stock_code' => '005930', 'corp_name' => 'Existing', 'modify_date' => '2025-01-01', 'is_active' => true]);
        $this->respondWithXml('<result>'.$this->row('bad-code', '005930', 'Changed').'</result>');

        $this->artisan('dart:sync-companies')
            ->expectsOutputToContain('stage=xml, reason=corp_code_invalid')
            ->assertFailed();

        Log::shouldHaveReceived('error')->once()->with('Open DART company synchronization failed.', [
            'stage' => 'xml', 'reason' => 'corp_code_invalid',
        ]);
        $this->assertDatabaseHas('companies', ['corp_code' => '00000001', 'corp_name' => 'Existing', 'is_active' => true]);
    }

    public function test_minimum_count_failure_reports_its_stage_and_rolls_back(): void
    {
        Log::spy();
        config()->set('services.dart.minimum_companies', 2);
        $this->respondWithXml('<result>'.$this->row('00000001', '005930', 'Company').'</result>');

        $this->artisan('dart:sync-companies')
            ->expectsOutputToContain('stage=minimum_count, reason=too_few_companies')
            ->assertFailed();

        Log::shouldHaveReceived('error')->once()->with('Open DART company synchronization failed.', [
            'stage' => 'minimum_count', 'reason' => 'too_few_companies',
        ]);
        $this->assertSame(0, Company::count());
    }

    public function test_connection_errors_do_not_expose_exception_messages(): void
    {
        Log::spy();
        $this->connectionFails = true;

        $this->artisan('dart:sync-companies')
            ->expectsOutputToContain('stage=download, reason=connection_failed')
            ->doesntExpectOutputToContain('test-secret-key')
            ->doesntExpectOutputToContain('private-connection')
            ->assertFailed();

        Log::shouldHaveReceived('error')->once()->with('Open DART company synchronization failed.', [
            'stage' => 'download', 'reason' => 'connection_failed',
        ]);
        $this->assertSame(3, $this->requestCount);
    }

    public function test_unexpected_command_failure_never_logs_exception_details(): void
    {
        Log::spy();
        $this->mock(OpenDartService::class, function ($mock) {
            $mock->shouldReceive('syncCompanies')->once()->andThrow(new \RuntimeException('test-secret-key private-exception'));
        });

        $this->artisan('dart:sync-companies')
            ->expectsOutputToContain('reason=unexpected_error')
            ->doesntExpectOutputToContain('test-secret-key')
            ->doesntExpectOutputToContain('private-exception')
            ->assertFailed();

        Log::shouldHaveReceived('error')->once()->with('Open DART company synchronization failed.', [
            'stage' => 'unknown', 'reason' => 'unexpected_error',
        ]);
    }

    private function row(string $corpCode, string $stockCode, string $name): string
    {
        return '<list><corp_code>'.$corpCode.'</corp_code><corp_name>'.$name.'</corp_name><corp_eng_name>Example</corp_eng_name><stock_code>'.$stockCode.'</stock_code><modify_date>20250101</modify_date></list>';
    }

    private function respondWithXml(string $xml): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dart-test-');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('CORPCODE.xml', $xml);
        $zip->close();
        $body = file_get_contents($path);
        unlink($path);
        $this->responseBody = $body;
    }
}
