<div>
    <x-slot:title>
        Update Settings | Coolify
    </x-slot>

    <x-settings.layout>
        <form wire:submit="submit" class="application-settings-form flex min-w-0 flex-col gap-6">
            {{-- Corelix Enhanced: the form now edits only the check frequency and the registry; the registry
                 listbox is deferred, so it must be a target or a registry-only change never shows the bar (COR-147) --}}
            <x-unsaved-bar action="submit" targets="update_check_frequency,docker_registry_url" />

            {{-- Corelix Enhanced: no Upgrade / Check now actions; upstream updates would replace the Corelix image (COR-147) --}}
            <x-application.settings-section title="Updates"
                helper="How often this instance checks for Coolify releases, and the registry it pulls Coolify images from.">
                <div class="grid gap-4 lg:grid-cols-2">
                    {{-- Corelix Enhanced: channel, custom tag and their callouts replaced by the managed-updates notice (COR-147) --}}
                    <div class="lg:col-span-2">
                        <x-callout type="info" title="Upstream updates are disabled">
                            {{ \CorelixIo\Platform\Support\Updater\UpdaterGuard::MESSAGE }}
                        </x-callout>
                    </div>

                    <x-forms.input required id="update_check_frequency" label="Check frequency"
                        placeholder="0 * * * *"
                        helper="A cron expression or preset such as hourly, daily, weekly, monthly, or yearly." />

                    <x-forms.listbox id="docker_registry_url" label="Docker registry" :options="[
                        ['value' => 'docker.io', 'label' => 'Docker Hub'],
                        ['value' => 'ghcr.io', 'label' => 'GitHub Container Registry'],
                    ]"
                        helper="Switch registries if the current source is rate limited." />
                    {{-- Corelix Enhanced: automatic updates and their frequency removed; UpdaterGuard keeps auto-update off (COR-147) --}}
                </div>
            </x-application.settings-section>
        </form>
    </x-settings.layout>
</div>
