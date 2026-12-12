<?php

namespace CorelixIo\Platform\Console\Commands;

use CorelixIo\Platform\Services\AccessGrantMigrator;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

/**
 * Converts project_user / environment_user rows to upstream access grants (ADR-0003 Area 1).
 *
 * The same conversion runs once as the `2026_11_12_000001` migration. This command is for the
 * review before it (`--dry-run`, which also works on a database that has no `team_user.access`
 * yet) and for re-running it after a failed deploy. Rows that already have grants are skipped.
 */
class MigrateAccessGrants extends Command
{
    use ConfirmableTrait;

    protected $signature = 'corelix:access:migrate
        {--dry-run : Print the before/after matrix and write nothing}
        {--json : Print the plan as JSON (with --dry-run)}
        {--force : Write in production without asking}';

    protected $description = 'Convert Granular Permissions rows (project_user, environment_user) to upstream access grants';

    public function handle(AccessGrantMigrator $migrator): int
    {
        $plan = $migrator->plan();

        if ($this->option('json')) {
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->printPlan($plan);
        }

        if ($this->option('dry-run')) {
            // With --json, stdout must stay one JSON document (`> plan.json | jq` in the upgrade runbook).
            if (! $this->option('json')) {
                $this->info('Dry run: nothing written.');
            }

            return self::SUCCESS;
        }

        if (! $plan['has_access_column']) {
            $this->error('team_user.access does not exist: run the Coolify v4.6 migrations first.');

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $counts = $migrator->apply($plan, 'cli');
        $this->info("Written: {$counts['migrate']} with grants, {$counts['lockout']} with no access, {$counts['raced']} already set meanwhile.");

        return self::SUCCESS;
    }

    /**
     * @param  array{enforced: bool, cascade: bool, has_access_column: bool, rows: list<array>}  $plan
     */
    private function printPlan(array $plan): void
    {
        $this->line('Old resolver enforced: '.($plan['enforced'] ? 'yes' : 'no (nothing will be written)')
            .' [CORELIX_PLATFORM, GRANULAR_PERMISSIONS, project_user older than upstream grants]');
        $this->line('cascade_permissions: '.($plan['cascade'] ? 'on' : 'off'));
        $this->line('team_user.access column: '.($plan['has_access_column'] ? 'present' : 'missing'));

        $this->table(
            ['Team', 'Member', 'Role', 'Status', 'Before (project_user / environment_user)', 'After (grants)', 'Notes'],
            array_map(fn (array $row) => [
                $row['team_id'],
                $row['email'] ?? "user #{$row['user_id']}",
                $row['role'],
                $row['status'],
                implode("\n", $row['before']) ?: '-',
                implode("\n", array_map(
                    fn (array $grant) => $grant['scope'].($grant['uuid'] !== null ? ':'.$grant['uuid'] : '').' = '.implode('+', $grant['levels']),
                    $row['grants'],
                )) ?: ($row['status'] === AccessGrantMigrator::STATUS_LOCKOUT ? '[] (sees nothing)' : '-'),
                implode("\n", $row['notes']) ?: '',
            ], $plan['rows']),
        );

        $counts = array_count_values(array_column($plan['rows'], 'status'));
        ksort($counts);
        $this->line('Totals: '.implode(', ', array_map(fn ($status, $count) => "{$status}={$count}", array_keys($counts), $counts)));
    }
}
