<?php

namespace CorelixIo\Platform\Support\Updater;

use App\Actions\Server\UpdateCoolify;
use Illuminate\Support\Facades\Log;

/**
 * Replaces upstream's UpdateCoolify action in the container (see UpdaterGuard). Loaded only
 * when the upstream class exists, so the parent is always resolvable.
 */
class BlockedUpdateCoolify extends UpdateCoolify
{
    public function handle($manual_update = false)
    {
        Log::warning('Corelix: blocked an upstream Coolify update.', ['manual' => (bool) $manual_update]);

        // The Upgrade button writes this message to the upgrade status the UI shows. The scheduled
        // path returns quietly: a throw there would send an "automatic update failed" notification.
        if ($manual_update) {
            throw new UpstreamUpdateBlockedException(UpdaterGuard::MESSAGE);
        }

        return null;
    }
}
