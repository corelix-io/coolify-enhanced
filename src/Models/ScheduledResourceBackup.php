<?php

namespace CorelixIo\Platform\Models;

use App\Enums\AccessLevel;
use App\Models\S3Storage;
use App\Models\Team;
use App\Services\Access\AccessResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;

class ScheduledResourceBackup extends Model
{
    protected $fillable = [
        'uuid', 'description', 'enabled', 'backup_type', 'resource_type', 'resource_id',
        'team_id', 'save_s3', 'disable_local_backup', 's3_storage_id', 'frequency', 'timezone',
        'timeout', 'retention_amount_locally', 'retention_days_locally',
        'retention_max_storage_locally', 'retention_amount_s3', 'retention_days_s3',
        'retention_max_storage_s3',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'save_s3' => 'boolean',
        'disable_local_backup' => 'boolean',
        'retention_amount_locally' => 'integer',
        'retention_days_locally' => 'integer',
        'retention_max_storage_locally' => 'decimal:7',
        'retention_amount_s3' => 'integer',
        'retention_days_s3' => 'integer',
        'retention_max_storage_s3' => 'decimal:7',
        'timeout' => 'integer',
    ];

    /**
     * Supported backup types.
     */
    public const TYPE_VOLUME = 'volume';

    public const TYPE_CONFIGURATION = 'configuration';

    public const TYPE_FULL = 'full';

    public const TYPE_COOLIFY_INSTANCE = 'coolify_instance';

    public const TYPES = [
        self::TYPE_VOLUME,
        self::TYPE_CONFIGURATION,
        self::TYPE_FULL,
        self::TYPE_COOLIFY_INSTANCE,
    ];

    /**
     * Resource classes a per-resource backup schedule may target.
     */
    public const RESOURCE_TYPES = [
        'App\\Models\\Application',
        'App\\Models\\Service',
        'App\\Models\\StandalonePostgresql',
        'App\\Models\\StandaloneMysql',
        'App\\Models\\StandaloneMariadb',
        'App\\Models\\StandaloneMongodb',
        'App\\Models\\StandaloneRedis',
        'App\\Models\\StandaloneKeydb',
        'App\\Models\\StandaloneDragonfly',
        'App\\Models\\StandaloneClickhouse',
    ];

    /**
     * A coolify_instance backup tars all of /data/coolify (APP_KEY, SSH keys), so it may only
     * be owned by the root team (id 0). Strict on purpose: team 0 is valid, null/'' are not.
     */
    public function isInstanceBackupPermitted(): bool
    {
        $teamId = $this->team_id;

        return is_numeric($teamId) && (int) $teamId === 0;
    }

    /**
     * Whether $user may READ this schedule (row + executions) in team $teamId (COR-94).
     *
     * Team scoping alone is not enough: a member granted project A must not see a project B
     * schedule. Instance schedules need instance admin plus team-wide read (COR-59), so a
     * scoped token never reaches them. Resource schedules follow
     * upstream's AccessResolver: team-wide read (owners, admins, members without stored grants)
     * sees every row; anyone else needs read on the backed-up resource. Fails closed when the
     * resource is gone or hidden. $teamWide lets list callers resolve that check once.
     */
    public function isVisibleTo(mixed $user, int $teamId, ?bool $teamWide = null): bool
    {
        if (! is_object($user) || ! is_numeric($this->team_id) || (int) $this->team_id !== $teamId) {
            return false;
        }

        $resolver = app(AccessResolver::class);

        if ($this->backup_type === self::TYPE_COOLIFY_INSTANCE) {
            // Also team-wide read, so a project-scoped token on an instance admin does not
            // reach the /data/coolify schedules (COR-95 finding 1).
            return $teamId === 0
                && method_exists($user, 'isInstanceAdmin') && $user->isInstanceAdmin()
                && ($teamWide ?? $resolver->allowsTeamWide($user, AccessLevel::Read, $teamId));
        }

        if ($teamWide ?? $resolver->allowsTeamWide($user, AccessLevel::Read, $teamId)) {
            return true;
        }

        if (! in_array($this->resource_type, self::RESOURCE_TYPES, true)) {
            return false;
        }

        $resource = $this->resource;

        return $resource !== null && $resolver->allows($user, AccessLevel::Read, $resource);
    }

    /**
     * The schedules in $backups that $user may read in team $teamId (see isVisibleTo()).
     *
     * @param  iterable<self>  $backups
     * @return Collection<int, self>
     */
    public static function visibleTo(iterable $backups, mixed $user, int $teamId): Collection
    {
        $teamWide = is_object($user) && app(AccessResolver::class)->allowsTeamWide($user, AccessLevel::Read, $teamId);

        return Collection::make($backups)
            ->filter(fn (self $backup) => $backup->isVisibleTo($user, $teamId, $teamWide))
            ->values();
    }

    /**
     * The resource being backed up (Application, Service, or Database).
     */
    public function resource(): MorphTo
    {
        return $this->morphTo('resource');
    }

    public function s3(): BelongsTo
    {
        return $this->belongsTo(S3Storage::class, 's3_storage_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function executions(): HasMany
    {
        return $this->hasMany(ScheduledResourceBackupExecution::class);
    }

    public function latest_log(): HasOne
    {
        return $this->hasOne(ScheduledResourceBackupExecution::class)->latest();
    }

    /**
     * Resolve the server from the resource relationship chain.
     */
    public function resolveServer()
    {
        // Coolify instance backups always run on the local server (id=0)
        if ($this->backup_type === self::TYPE_COOLIFY_INSTANCE) {
            return \App\Models\Server::find(0);
        }

        $resource = $this->resource;
        if (! $resource) {
            return null;
        }

        // Application
        if (method_exists($resource, 'destination') && $resource->destination) {
            return $resource->destination->server ?? null;
        }

        // Service
        if (method_exists($resource, 'server') && $resource->server) {
            return $resource->server;
        }

        return null;
    }

    /**
     * Get the container name(s) for this resource.
     *
     * Prefers runtime Docker label discovery (via NetworkService) before naming conventions.
     */
    public function getContainerNames(): array
    {
        $resource = $this->resource;
        if (! $resource) {
            return [];
        }

        if (class_exists(\CorelixIo\Platform\Services\NetworkService::class)) {
            return \CorelixIo\Platform\Services\NetworkService::getContainerNames($resource);
        }

        if ($resource instanceof \App\Models\Application) {
            return [$resource->uuid];
        }

        if ($resource instanceof \App\Models\Service) {
            $containers = [];
            foreach ($resource->applications as $app) {
                $containers[] = "{$app->name}-{$resource->uuid}";
            }
            foreach ($resource->databases as $db) {
                $containers[] = "{$db->name}-{$resource->uuid}";
            }

            return $containers;
        }

        if (property_exists($resource, 'uuid')) {
            return [$resource->uuid];
        }

        return [];
    }
}
