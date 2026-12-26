<?php

namespace App\Services;

/** Advisory only: a candidate is never authorization to delete a backup. */
class BackupRetentionPolicy
{
    /** @param array<int, array{id:string,type:string,completed_at:int,verified:bool,managed:bool}> $backups */
    public function candidates(array $backups, int $now): array
    {
        $periods = ['development_mariadb' => 30, 'production_sqlite' => 90];
        $groups = [];
        foreach ($backups as $backup) {
            if (! is_string($backup['id'] ?? null) || ! is_string($backup['type'] ?? null)
                || ! is_int($backup['completed_at'] ?? null) || ! is_bool($backup['verified'] ?? null)
                || ! is_bool($backup['managed'] ?? null)) {
                throw new \InvalidArgumentException('invalid_backup_record');
            }
            if (isset($periods[$backup['type']]) && $backup['managed'] && $backup['verified'] && $backup['completed_at'] <= $now) {
                $groups[$backup['type']][] = $backup;
            }
        }
        $result = [];
        foreach ($groups as $type => $entries) {
            usort($entries, fn ($a, $b) => ($b['completed_at'] <=> $a['completed_at']) ?: strcmp($a['id'], $b['id']));
            foreach ($entries as $index => $entry) {
                if ($index >= 3 && $now - $entry['completed_at'] >= $periods[$type] * 86400) $result[] = $entry['id'];
            }
        }
        return $result;
    }
}
