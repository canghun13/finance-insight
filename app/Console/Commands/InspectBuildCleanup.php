<?php

namespace App\Console\Commands;

use App\Services\BuildDeploymentLock;
use App\Services\BuildAssetObservations;
use App\Services\BuildCleanupAudit;
use App\Services\BuildCleanupContext;
use App\Services\FinancialAccountStorageReport;
use App\Services\FinancialAutomationStorageGuard;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Throwable;

class InspectBuildCleanup extends Command
{
    protected $signature = 'build:cleanup {--dry-run : Inspect and preserve all assets} {--apply : Delete revalidated eligible assets}';
    protected $description = 'Inspect or clean build assets under the deployment lock.';

    public function handle(BuildDeploymentLock $lock, FinancialAccountStorageReport $report, FinancialAutomationStorageGuard $guard, BuildAssetObservations $observations, BuildCleanupAudit $audit, BuildCleanupContext $context): int
    {
        if ((bool) $this->option('dry-run') === (bool) $this->option('apply')) {
            $this->error('Specify exactly one of --dry-run or --apply.');
            return self::FAILURE;
        }
        $handle = $lock->acquire();
        if (! $handle) { $this->error('Build deployment or maintenance is busy.'); return self::FAILURE; }
        $lease = null;
        $mutated = false;
        try {
            $project = $context->project();
            if (realpath($project) !== $project || realpath($project.'/storage') === false || realpath($project.'/storage') !== realpath(storage_path())) throw new \RuntimeException('unsafe_project');
            $build = $project.'/public/build';
            $lease = $report->beginExecution();
            if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
            $problem = $guard->check();
            if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
            $process = new Process(['node', base_path('scripts/build-inventory.mjs'), $build, '--snapshot'], base_path());
            $process->setTimeout(60);
            $process->run();
            if (! $process->isSuccessful()) throw new \RuntimeException('inventory_failed');
            $observed = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($observed['unclassified'] ?? null) || ! is_array($observed['referenced'] ?? null)) throw new \RuntimeException('invalid_snapshot');
            $data = ['protected' => array_column($observed['referenced'], 'file'), 'unclassified' => $observed['unclassified'],
                'deletable' => [], 'reclaimable_bytes' => 0, 'actual_reclaimed_bytes' => 0];
            $data['protected_reasons'] = [
                'current_manifest' => $data['protected'],
                'history_or_session_uncertain' => array_column($data['unclassified'], 'file'),
            ];
            $data['observation_count'] = count($observations->record($observed['unclassified']));
            $plan = $this->plan($project);
            if (! is_array($plan['decisions'] ?? null) || ($plan['current_manifest_sha256'] ?? null) !== ($observed['manifest_sha256'] ?? null)) throw new \RuntimeException('retention_plan_invalid');
            $data['retention_decisions'] = $plan['decisions'];
            $eligible = array_values(array_filter($plan['decisions'], fn ($item) => ($item['reason'] ?? null) === 'eligible'));
            $scheduled = array_slice($eligible, 0, 5);
            $data['deletable'] = $scheduled;
            $data['eligible_total'] = count($eligible);
            $data['max_assets_per_run'] = 5;
            $data['reclaimable_bytes'] = array_sum(array_column($scheduled, 'bytes'));
            if ($this->option('dry-run')) {
                $journal = ['version' => 1, 'id' => bin2hex(random_bytes(16)), 'status' => 'dry_run', 'started_at' => gmdate('c'),
                    'attempts' => [], 'actual_reclaimed_bytes' => 0, 'reclaimable_bytes' => $data['reclaimable_bytes'],
                    'current_manifest_sha256' => $plan['current_manifest_sha256'], 'decisions' => $plan['decisions'], 'protected' => $data['protected']];
                $audit->write($journal);
                $data['run_id'] = $journal['id'];
            }
            if ($this->option('apply')) {
                if (realpath($build) !== $build) throw new \RuntimeException('unsafe_build');
                $audit->recover($build);
                $journal = ['version' => 1, 'id' => bin2hex(random_bytes(16)), 'status' => 'running', 'started_at' => gmdate('c'), 'attempts' => [],
                    'actual_reclaimed_bytes' => 0, 'reclaimable_bytes' => $data['reclaimable_bytes'], 'current_manifest_sha256' => $plan['current_manifest_sha256'],
                    'decisions' => $plan['decisions'], 'protected' => $data['protected']];
                $audit->write($journal);
                // Bound repeated full-history checks and I/O on shared hosting.
                foreach ($scheduled as $candidate) {
                    if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('lease_lost');
                    $problem = $guard->check();
                    if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
                    $fresh = $this->plan($project);
                    $matching = array_values(array_filter($fresh['decisions'] ?? [], fn ($item) => ($item['file'] ?? null) === ($candidate['file'] ?? null)));
                    if (count($matching) !== 1 || ($matching[0]['reason'] ?? null) !== 'eligible' || ($matching[0]['sha256'] ?? null) !== ($candidate['sha256'] ?? null)) throw new \RuntimeException('candidate_changed');
                    $problem = $guard->check();
                    if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
                    $name = $candidate['file'] ?? '';
                    if (! is_string($name) || ! preg_match('/\Aassets\/[A-Za-z0-9_.-]+\z/', $name) || str_contains($name, '..')) throw new \RuntimeException('unsafe_asset');
                    $path = $build.'/'.$name;
                    clearstatcache(true, $path);
                    $stat = @lstat($path);
                    if (! $stat || is_link($path) || ! is_file($path) || realpath($path) !== $path || $stat['nlink'] !== 1 || hash_file('sha256', $path) !== $candidate['sha256']) throw new \RuntimeException('asset_changed');
                    $journal['attempts'][] = ['file' => $name, 'sha256' => $candidate['sha256'], 'bytes' => $stat['size'], 'state' => 'pending'];
                    $audit->write($journal);
                    $problem = $guard->check();
                    if ($problem !== null && $problem !== 'quota_full') throw new \RuntimeException($problem);
                    clearstatcache(true, $path);
                    $final = @lstat($path);
                    if (! $final || is_link($path) || $final['dev'] !== $stat['dev'] || $final['ino'] !== $stat['ino']
                        || $final['size'] !== $stat['size'] || $final['nlink'] !== 1 || hash_file('sha256', $path) !== $candidate['sha256']
                        || hash_file('sha256', $build.'/manifest.json') !== ($fresh['current_manifest_sha256'] ?? null)
                        || hash_file('sha256', $build.'/fonts-manifest.json') !== ($fresh['current_fonts_manifest_sha256'] ?? null)
                        || hash_file('sha256', $build.'/build-capabilities.json') !== ($fresh['recovery']['metadata_sha256'] ?? null)) throw new \RuntimeException('asset_changed');
                    if (! unlink($path)) throw new \RuntimeException('unlink_failed');
                    $mutated = true;
                    $index = count($journal['attempts']) - 1;
                    $journal['attempts'][$index]['state'] = 'removed';
                    $journal['actual_reclaimed_bytes'] += $stat['size'];
                    $audit->write($journal);
                }
                $lease->release(); $lease = null;
                $lease = $report->beginExecution();
                if (! $lease->isActiveFor(config('financial_automation.quota_report_path'))) throw new \RuntimeException('quota_unknown');
                $journal['status'] = 'completed';
                $journal['finished_at'] = gmdate('c');
                $audit->write($journal);
                $data['actual_reclaimed_bytes'] = $journal['actual_reclaimed_bytes'];
                $data['run_id'] = $journal['id'];
            }
            $this->line(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($mutated ? 'Build cleanup stopped after changes; inspect the audit and storage report.' : 'Build cleanup failed; this invocation removed no files.');
            return self::FAILURE;
        } finally {
            if ($lease) $lease->release();
            $lock->release($handle);
        }
    }

    private function plan(string $project): array
    {
        $planner = new Process(['node', base_path('scripts/build-cleanup-plan.mjs'), $project], base_path());
        $planner->setTimeout(60);
        $planner->run();
        if (! $planner->isSuccessful()) throw new \RuntimeException('retention_plan_failed');
        $result = json_decode($planner->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($result)) throw new \RuntimeException('retention_plan_invalid');
        return $result;
    }
}
