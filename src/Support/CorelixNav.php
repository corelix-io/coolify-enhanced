<?php

namespace CorelixIo\Platform\Support;

/**
 * Corelix entries for Coolify's main navigation.
 *
 * Coolify v4.6.0 renders the whole menu from a PHP array in components/navbar.blade.php.
 * The navbar overlay spreads settingsItems() into the Settings children and
 * infrastructureItems() into the Infrastructure section, so our pages use upstream's nav
 * mechanism instead of JS injection or a settings sidebar.
 */
class CorelixNav
{
    /**
     * @param  bool  $enabled  corelix-platform.enabled
     * @param  bool  $canManage  user is admin or owner
     * @param  array<string, bool>  $features  feature key => enabled
     * @param  bool  $hasDnsRoute  settings.dns is registered
     * @return list<array{label: string, icon: string, route: string, sectionStart?: bool}>
     */
    public static function build(bool $enabled, bool $canManage, array $features, bool $hasDnsRoute): array
    {
        if (! $enabled) {
            return [];
        }

        $items = [
            ['label' => 'Restore', 'icon' => 'upload', 'route' => 'settings.restore-backup', 'sectionStart' => true],
        ];

        if (! $canManage) {
            return $items;
        }

        $items[] = ['label' => 'Templates', 'icon' => 'file-content', 'route' => 'settings.custom-templates'];
        $items[] = ['label' => 'Networks', 'icon' => 'network', 'route' => 'settings.networks'];
        $items[] = ['label' => 'Appearance', 'icon' => 'sliders', 'route' => 'settings.appearance'];

        if ($hasDnsRoute) {
            $items[] = ['label' => 'DNS Providers', 'icon' => 'globe', 'route' => 'settings.dns'];
        }

        if ($features['WHITELABELING'] ?? false) {
            $items[] = ['label' => 'Branding', 'icon' => 'shield-star', 'route' => 'settings.branding'];
        }

        return $items;
    }

    /**
     * @return list<array{label: string, icon: string, route: string}>
     */
    public static function buildInfrastructure(bool $enabled, bool $clusterConfig, bool $featureEnabled, bool $routeExists, bool $teamHasClusters): array
    {
        if (! $enabled || ! $clusterConfig || ! $featureEnabled || ! $routeExists || ! $teamHasClusters) {
            return [];
        }

        return [['label' => 'Clusters', 'icon' => 'layers', 'route' => 'clusters.index']];
    }

    /**
     * Infrastructure entries for the current request (Clusters, only once the team has one).
     */
    public static function infrastructureItems(): array
    {

        return [];
    }

    /**
     * Settings items resolved for the current request, shaped like the entries in the navbar array.
     */
    public static function settingsItems(): array
    {
        $user = auth()->user();

        $items = static::build(
            (bool) config('corelix-platform.enabled', false),
            (bool) ($user?->isAdmin() || $user?->isOwner()),
            ['WHITELABELING' => Feature::enabled('WHITELABELING')],
            \Route::has('settings.dns'),
        );

        return array_map(fn (array $item): array => [
            'label' => $item['label'],
            'icon' => $item['icon'],
            'href' => route($item['route']),
            'active' => request()->routeIs($item['route']),
            'sectionStart' => $item['sectionStart'] ?? false,
        ], $items);
    }
}
