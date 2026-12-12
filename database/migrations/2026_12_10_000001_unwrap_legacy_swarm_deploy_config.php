<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * COR-131 (W-14 legacy rows): before COR-64 the Swarm configuration form saved
 * `{deploy: {...}, healthcheck: {...}}` (base64 YAML) into applications.swarm_placement_constraints.
 * ApplicationDeploymentJob array_merges that column into the service's `deploy` block, so those
 * rows rendered an invalid `deploy.deploy` / `deploy.healthcheck` until someone re-saved the form.
 *
 * Rewrite them to the deploy contents only, the shape the form saves today. Only rows whose top
 * level is exactly `deploy` (+ optional `healthcheck`) are touched; upstream's free-form
 * constraint YAML and anything unparseable stay as they are. The dropped `healthcheck` was never
 * applied (it sat inside `deploy`, where Swarm ignores it); Coolify's own health check settings
 * are the supported path. Ships in free builds too, so a pro→free downgrade still deploys.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('applications') || ! Schema::hasColumn('applications', 'swarm_placement_constraints')) {
            return;
        }

        $fixed = 0;

        DB::table('applications')
            ->select(['id', 'swarm_placement_constraints'])
            ->whereNotNull('swarm_placement_constraints')
            ->chunkById(200, function ($rows) use (&$fixed) {
                foreach ($rows as $row) {
                    $unwrapped = self::unwrap($row->swarm_placement_constraints);
                    if ($unwrapped === null) {
                        continue;
                    }
                    DB::table('applications')->where('id', $row->id)->update(['swarm_placement_constraints' => $unwrapped]);
                    $fixed++;
                }
            });

        if ($fixed > 0) {
            Log::info("Corelix: unwrapped {$fixed} legacy Swarm deploy configuration(s) (COR-131)");
        }
    }

    /** One-way: the legacy shape produced an invalid compose file, so there is nothing to restore. */
    public function down(): void {}

    /**
     * Base64 YAML of the deploy contents for a legacy-shaped value, or null to leave it as is.
     */
    public static function unwrap(?string $encoded): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }

        $yaml = base64_decode($encoded, true);
        if ($yaml === false) {
            return null;
        }

        try {
            $parsed = Yaml::parse($yaml);
        } catch (ParseException) {
            return null;
        }

        if (! is_array($parsed) || ! is_array($parsed['deploy'] ?? null)
            || array_diff(array_keys($parsed), ['deploy', 'healthcheck']) !== []) {
            return null;
        }

        return base64_encode(Yaml::dump($parsed['deploy'], 10, 2));
    }
};
