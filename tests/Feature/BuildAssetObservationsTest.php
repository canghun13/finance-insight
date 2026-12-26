<?php

namespace Tests\Feature;

use App\Services\BuildAssetObservations;
use Tests\TestCase;

class BuildAssetObservationsTest extends TestCase
{
    public function test_first_observation_is_persistent_and_never_reset(): void
    {
        $old = storage_path();
        $dir = sys_get_temp_dir().'/build-observations-'.bin2hex(random_bytes(12));
        mkdir($dir.'/app/private', 0700, true);
        $this->app->useStoragePath($dir);
        $path = $dir.'/app/private/build-asset-observations.json';
        try {
            $service = app(BuildAssetObservations::class);
            $first = $service->record([['file' => 'assets/old.js', 'sha256' => str_repeat('a', 64)]]);
            $again = $service->record([['file' => 'assets/old.js', 'sha256' => str_repeat('b', 64)]]);
            $this->assertSame($first, $again);
            $this->assertSame(str_repeat('a', 64), $again[0]['sha256']);
            $this->assertSame(0, fileperms($path) & 0077);
            file_put_contents($path, '{broken');
            try { $service->record([['file' => 'assets/new.js', 'sha256' => str_repeat('c', 64)]]); $this->fail('Invalid observations accepted.'); }
            catch (\JsonException $exception) { $this->assertSame('{broken', file_get_contents($path)); }
        } finally {
            $this->app->useStoragePath($old);
            @unlink($path);
            rmdir($dir.'/app/private'); rmdir($dir.'/app'); rmdir($dir);
        }
    }
}
