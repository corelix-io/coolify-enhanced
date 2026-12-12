<?php

namespace CorelixIo\Platform\Http\Controllers\Api;

use App\Enums\AccessLevel;
use App\Models\S3Storage;
use App\Services\Access\AccessResolver;
use CorelixIo\Platform\Jobs\ResourceBackupJob;
use CorelixIo\Platform\Models\ScheduledResourceBackup;
use CorelixIo\Platform\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Visus\Cuid2\Cuid2;

class ResourceBackupController extends Controller
{
    public function __construct()
    {
        // Safety: abort if the feature has been disabled
        if (! config('corelix-platform.enabled', false)) {
            abort(404);
        }
    }

    /**
     * List the current team's resource backups that the caller can read.
     */
    public function index(Request $request)
    {
        $teamId = PermissionService::resolveActiveTeamId();
        if ($teamId === null) {
            abort(403, 'No active team.');
        }

        $backups = ScheduledResourceBackup::where('team_id', $teamId)
            ->with('latest_log')
            ->get();

        // Team scoping is not enough: only rows whose resource the caller can read (COR-94).
        return response()->json(ScheduledResourceBackup::visibleTo($backups, $request->user(), $teamId));
    }

    /**
     * Create a new resource backup schedule.
     */
    public function store(Request $request)
    {
        PermissionService::requireTeamAdmin($request->user());

        $validated = $request->validate([
            'backup_type' => 'required|in:volume,configuration,full,coolify_instance',
            'resource_type' => 'required_unless:backup_type,coolify_instance|string',
            'resource_id' => 'required_unless:backup_type,coolify_instance|integer',
            'enabled' => 'nullable|boolean',
            'frequency' => 'nullable|string|max:100',
            'timezone' => 'nullable|string|max:100',
            'timeout' => 'nullable|integer|min:60',
            'save_s3' => 'nullable|boolean',
            'disable_local_backup' => 'nullable|boolean',
            's3_storage_id' => 'nullable|integer|exists:s3_storages,id',
            'retention_amount_locally' => 'nullable|integer|min:0',
            'retention_days_locally' => 'nullable|integer|min:0',
            'retention_amount_s3' => 'nullable|integer|min:0',
            'retention_days_s3' => 'nullable|integer|min:0',
        ]);

        $teamId = PermissionService::resolveActiveTeamId();
        if ($teamId === null) {
            abort(403, 'No active team.');
        }

        if ($validated['backup_type'] === ScheduledResourceBackup::TYPE_COOLIFY_INSTANCE) {
            PermissionService::requireInstanceAdmin($request->user(), $teamId);
            // The role check ignores token scopes: a project-scoped token must not schedule
            // an instance backup (COR-96).
            if (! app(AccessResolver::class)->allowsTeamWide($request->user(), AccessLevel::Write, $teamId)) {
                abort(403, 'This token cannot manage instance backups.');
            }
        }

        if (! empty($validated['s3_storage_id'])) {
            $storage = S3Storage::query()
                ->where('id', $validated['s3_storage_id'])
                ->where('team_id', $teamId)
                ->first();

            if (! $storage) {
                abort(422, 'S3 storage does not belong to your team.');
            }

            // Coolify 4.7 stores SFTP/FTPS/WebDAV destinations in S3Storage too; the resource
            // backup upload speaks S3 only (COR-152).
            if (! $storage->isS3()) {
                abort(422, 'Resource backups upload to S3 storages only. Select an S3 storage.');
            }
        }

        // coolify_instance doesn't need a resource
        if ($validated['backup_type'] === 'coolify_instance') {
            $validated['resource_type'] = 'coolify_instance';
            $validated['resource_id'] = 0;
        } else {
            // Verify resource exists and belongs to the user's team
            $allowedTypes = ScheduledResourceBackup::RESOURCE_TYPES;

            if (! in_array($validated['resource_type'], $allowedTypes, true)) {
                abort(422, 'Invalid resource_type.');
            }

            // Team-scope the lookup itself: a missing id and another team's id both answer 404, so the
            // endpoint is not an oracle for resource ids across tenants (COR-128). Every RESOURCE_TYPES
            // class reaches its team through environment → project.
            $resourceClass = $validated['resource_type'];
            $resource = $resourceClass::query()
                ->whereKey($validated['resource_id'])
                ->whereRelation('environment.project', 'team_id', $teamId)
                ->first();

            if (! $resource) {
                abort(404, 'Resource not found.');
            }

            // Role and team checks ignore token scopes. Upstream's manageBackups needs Write on
            // the resource; hide resources the caller cannot read at all (COR-96).
            $resolver = app(AccessResolver::class);
            if (! $resolver->allows($request->user(), AccessLevel::Read, $resource)) {
                abort(404, 'Resource not found.');
            }
            if (! $resolver->allows($request->user(), AccessLevel::Write, $resource)) {
                abort(403, 'You cannot manage backups on this resource.');
            }
        }

        $backup = ScheduledResourceBackup::create(array_merge($validated, [
            'uuid' => (string) new Cuid2,
            'team_id' => $teamId,
            'enabled' => $validated['enabled'] ?? true,
            'frequency' => $validated['frequency'] ?? '0 2 * * *',
            'timeout' => $validated['timeout'] ?? 3600,
        ]));

        return response()->json($backup, 201);
    }

    /**
     * Show a specific resource backup schedule.
     */
    public function show(Request $request, string $uuid)
    {
        $teamId = PermissionService::resolveActiveTeamId();
        if ($teamId === null) {
            abort(403, 'No active team.');
        }

        $backup = ScheduledResourceBackup::where('uuid', $uuid)
            ->where('team_id', $teamId)
            ->with('executions')
            ->firstOrFail();

        // 404, not 403: do not confirm that a schedule exists on a resource the caller cannot read (COR-94).
        if (! $backup->isVisibleTo($request->user(), $teamId)) {
            abort(404);
        }

        return response()->json($backup);
    }

    /**
     * Trigger a backup immediately.
     */
    public function trigger(Request $request, string $uuid)
    {
        PermissionService::requireTeamAdmin($request->user());

        $teamId = PermissionService::resolveActiveTeamId();
        if ($teamId === null) {
            abort(403, 'No active team.');
        }

        $backup = ScheduledResourceBackup::where('uuid', $uuid)
            ->where('team_id', $teamId)
            ->firstOrFail();
        $this->authorizeMutation($request, $backup, AccessLevel::Deploy, $teamId);
        ResourceBackupJob::dispatch($backup);

        return response()->json(['message' => 'Backup job dispatched']);
    }

    /**
     * Delete a resource backup schedule.
     */
    public function destroy(Request $request, string $uuid)
    {
        PermissionService::requireTeamAdmin($request->user());

        $teamId = PermissionService::resolveActiveTeamId();
        if ($teamId === null) {
            abort(403, 'No active team.');
        }

        $backup = ScheduledResourceBackup::where('uuid', $uuid)
            ->where('team_id', $teamId)
            ->firstOrFail();
        $this->authorizeMutation($request, $backup, AccessLevel::Delete, $teamId);
        $backup->delete();

        return response()->json(['message' => 'Backup schedule deleted']);
    }

    /**
     * Authorize a mutation on an existing schedule (COR-96).
     *
     * requireTeamAdmin() checks the role only, so it ignores the token's `scopes` layer: an
     * owner's token limited to project A could otherwise act on every schedule in the team.
     * A schedule the caller cannot read is a 404 (same as show()); a readable one without
     * $level on its resource is a 403. coolify_instance rows stay instance-admin only
     * (COR-59) and also need $level team-wide, which a project-scoped token never has.
     */
    private function authorizeMutation(Request $request, ScheduledResourceBackup $backup, AccessLevel $level, int $teamId): void
    {
        $user = $request->user();

        if ($backup->backup_type === ScheduledResourceBackup::TYPE_COOLIFY_INSTANCE) {
            PermissionService::requireInstanceAdmin($user, $teamId);
            if (! app(AccessResolver::class)->allowsTeamWide($user, $level, $teamId)) {
                abort(403, 'This token cannot manage instance backups.');
            }

            return;
        }

        if (! $backup->isVisibleTo($user, $teamId)) {
            abort(404);
        }

        // An orphaned schedule (resource deleted, or an unknown type) has no target to check:
        // only a caller with $level team-wide may act on it, so admins can still clean it up.
        $resolver = app(AccessResolver::class);
        $resource = in_array($backup->resource_type, ScheduledResourceBackup::RESOURCE_TYPES, true) ? $backup->resource : null;
        $allowed = $resource === null
            ? $resolver->allowsTeamWide($user, $level, $teamId)
            : $resolver->allows($user, $level, $resource);

        if (! $allowed) {
            abort(403, 'You cannot '.($level === AccessLevel::Delete ? 'delete' : 'run').' this backup schedule.');
        }
    }
}
