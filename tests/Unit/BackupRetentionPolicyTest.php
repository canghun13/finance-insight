<?php

namespace Tests\Unit;

use App\Services\BackupRetentionPolicy;
use PHPUnit\Framework\TestCase;

class BackupRetentionPolicyTest extends TestCase
{
    public function test_only_old_verified_managed_backups_beyond_newest_three_are_candidates(): void
    {
        $now = 2000000000;
        $entries = [];
        foreach ([1, 2, 3, 31, 35] as $i => $days) {
            $entries[] = ['id' => 'dev-'.$i, 'type' => 'development_mariadb', 'completed_at' => $now - $days * 86400, 'verified' => true, 'managed' => true];
        }
        foreach (['legacy', 'unverified', 'settings', 'future'] as $id) {
            $entries[] = ['id' => $id, 'type' => $id === 'settings' ? 'settings' : 'production_sqlite', 'completed_at' => $id === 'future' ? $now + 1 : $now - 200 * 86400, 'verified' => $id !== 'unverified', 'managed' => $id !== 'legacy'];
        }
        self::assertSame(['dev-3', 'dev-4'], (new BackupRetentionPolicy)->candidates($entries, $now));
    }

    public function test_incomplete_records_fail_closed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BackupRetentionPolicy)->candidates([['id' => 'unknown']], time());
    }
}
