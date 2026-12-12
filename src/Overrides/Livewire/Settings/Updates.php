<?php

namespace App\Livewire\Settings;

use App\Jobs\CheckForUpdatesJob;
use App\Models\InstanceSettings;
use App\Models\Server;
use CorelixIo\Platform\Support\Updater\UpdaterGuard; // [CORELIX ENHANCED: notice text (COR-147)]
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked; // [CORELIX ENHANCED: read-only updater properties (COR-147)]
use Livewire\Attributes\Validate;
use Livewire\Component;

class Updates extends Component
{
    use AuthorizesRequests;

    public InstanceSettings $settings;

    public ?Server $server = null;

    #[Validate('string')]
    public string $auto_update_frequency;

    #[Validate('string|required')]
    public string $update_check_frequency;

    // [CORELIX ENHANCED: updater settings are read-only; UpdaterGuard forces them on every save (COR-147)]
    #[Locked]
    public bool $is_auto_update_enabled;

    #[Validate('required|string|in:docker.io,ghcr.io')]
    public string $docker_registry_url;

    // [CORELIX ENHANCED: locked, no rules: the forced `custom` channel has no tag, so upstream's
    // required_if rule failed every save on this page (COR-147)]
    #[Locked]
    public string $update_channel = 'stable';

    #[Locked]
    public ?string $update_custom_tag = null;

    public function mount()
    {
        if (! isInstanceAdmin()) {
            return redirect()->route('dashboard');
        }
        if (! isCloud()) {
            $this->server = Server::findOrFail(0);
        }

        $this->settings = instanceSettings();
        $this->auto_update_frequency = $this->settings->auto_update_frequency;
        $this->update_check_frequency = $this->settings->update_check_frequency;
        $this->is_auto_update_enabled = $this->settings->is_auto_update_enabled;
        $this->docker_registry_url = $this->settings->docker_registry_url ?: 'docker.io';
        $this->update_channel = $this->settings->update_channel;
        $this->update_custom_tag = $this->settings->update_custom_tag;
    }

    public function instantSave()
    {
        try {
            $this->authorize('update', $this->settings);
            // [CORELIX ENHANCED: save only the fields this page still edits; channel, custom tag,
            // auto-update and its frequency stay as UpdaterGuard forces them (COR-147)]
            $validated = $this->validate([
                'docker_registry_url' => ['required', 'string', 'in:docker.io,ghcr.io'],
            ]);
            $this->settings->update_check_frequency = $this->update_check_frequency;
            $this->settings->docker_registry_url = $validated['docker_registry_url'];
            $this->syncRegistryUrlToEnv($validated['docker_registry_url']);
            $channelChanged = false;
            // [END CORELIX ENHANCED: save only the fields this page still edits]
            $changedFields = auditChangedFields($this->settings);
            $this->settings->save();
            if ($channelChanged) {
                invalidate_versions_cache();
                (new CheckForUpdatesJob(cdnTries: 1))->handle();
                $this->dispatch('updateAvailable');
            }
            if ($changedFields !== []) {
                auditLog('ui.instance.settings.updated', [
                    'team_id' => null,
                    'resource' => 'instance',
                    'section' => 'updates',
                    'changed_fields' => $changedFields,
                ]);
            }
            $this->dispatch('success', 'Settings updated!');
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return handleError($e, $this);
        }
    }

    protected function syncRegistryUrlToEnv(string $registryUrl): void
    {
        if (! $this->server) {
            return;
        }

        try {
            instant_remote_process($this->registryEnvSyncCommand($registryUrl), $this->server);
        } catch (\Exception $e) {
            Log::warning('Failed to sync REGISTRY_URL to .env', [
                'error' => $e->getMessage(),
            ]);

            throw new \RuntimeException('Failed to sync REGISTRY_URL to .env. Settings were not saved.', previous: $e);
        }
    }

    /**
     * One command per line: the non-root sudo parser adds sudo to line starts, not to `then`/`else` branches,
     * and a `>>` redirect would be opened by the SSH user.
     *
     * @return list<string>
     */
    private function registryEnvSyncCommand(string $registryUrl): array
    {
        $envFile = '/data/coolify/source/.env';
        $sedExpression = escapeshellarg("s|^REGISTRY_URL=.*|REGISTRY_URL={$registryUrl}|");
        $registryLine = escapeshellarg("REGISTRY_URL={$registryUrl}");

        return [
            "if grep -q '^REGISTRY_URL=' {$envFile}; then",
            "    sed -i {$sedExpression} {$envFile}",
            'else',
            "    printf '%s\\n' {$registryLine} | tee -a {$envFile} > /dev/null",
            'fi',
        ];
    }

    public function submit()
    {
        try {
            $this->authorize('update', $this->settings);
            $this->resetErrorBag();
            $this->validate();

            // [CORELIX ENHANCED: auto-update is always off, so its frequency is never validated or saved (COR-147)]

            if (! validate_cron_expression($this->update_check_frequency)) {
                $this->dispatch('error', 'Invalid Cron / Human expression for Update Check Frequency.');
                if (empty($this->update_check_frequency)) {
                    $this->update_check_frequency = '0 * * * *';
                }

                return;
            }

            $this->instantSave();
            if ($this->server) {
                $this->server->setupDynamicProxyConfiguration();
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return handleError($e, $this);
        }
    }

    public function checkManually()
    {
        $this->authorize('update', $this->settings);
        // [CORELIX ENHANCED: no upstream version check; UpdaterGuard keeps new_version_available
        // false, so the result would always read "No new version available." (COR-147)]
        $this->dispatch('info', UpdaterGuard::MESSAGE);
        // [END CORELIX ENHANCED: no upstream version check]
    }

    public function render()
    {
        return view('livewire.settings.updates');
    }
}
