<?php

use CorelixIo\Platform\Support\Feature;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Corelix Platform API Routes
|--------------------------------------------------------------------------
|
| Feature-specific routes are loaded from routes/features/ by each
| feature's provider class. Only the shared GET /api/v1/features endpoint
| lives here; CorelixPlatformServiceProvider loads it for every edition
| with the same middleware stack as the feature route files (COR-128).
|
*/

Route::middleware(['auth:sanctum', 'api.token.team', \App\Http\Middleware\ApiAllowed::class, 'throttle:api', 'api.sensitive', \CorelixIo\Platform\Http\Middleware\AuditApiMutation::class])
    ->prefix('api/v1')
    ->group(function () {
        Route::get('/features', function () {
            return response()->json([
                'edition' => Feature::edition(),
                'features' => Feature::all(),
                'upgrade_url' => Feature::upgradeUrl(),
            ]);
        })->middleware('api.ability:read');
    });
