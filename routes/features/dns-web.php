<?php

use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth', 'verified', 'feature:DNS_PROVIDER_MANAGEMENT'])->group(function () {
    Route::get('settings/dns', \CorelixIo\Platform\Livewire\DnsProviderManager::class)
        ->name('settings.dns');
});

// The per-resource Domains sub-pages (`project.application.domains`, `project.service.domains`)
// are registered by Coolify v4.6 itself against the same Configuration components; our
// overlaid views branch on the route name. Do NOT re-register them here: a duplicate would
// shadow upstream's route (and its middleware) and, behind `feature:`, redirect upstream's
// native Domains page away when the flag is off (COR-62 W-07).
