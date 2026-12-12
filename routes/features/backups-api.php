<?php

use CorelixIo\Platform\Http\Controllers\Api\ResourceBackupController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'api.token.team', \App\Http\Middleware\ApiAllowed::class, 'throttle:api', 'api.sensitive', \CorelixIo\Platform\Http\Middleware\AuditApiMutation::class, 'feature:RESOURCE_BACKUPS'])
    ->prefix('api/v1')
    ->group(function () {
        Route::get('/resource-backups', [ResourceBackupController::class, 'index'])->middleware('api.ability:read');
        Route::post('/resource-backups', [ResourceBackupController::class, 'store'])->middleware(['api.ability:write', 'api.ability:deploy']);
        Route::get('/resource-backups/{uuid}', [ResourceBackupController::class, 'show'])->middleware('api.ability:read');
        Route::post('/resource-backups/{uuid}/trigger', [ResourceBackupController::class, 'trigger'])->middleware(['api.ability:write', 'api.ability:deploy']);
        Route::delete('/resource-backups/{uuid}', [ResourceBackupController::class, 'destroy'])->middleware('api.ability:delete');
    });
