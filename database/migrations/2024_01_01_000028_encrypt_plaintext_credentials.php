<?php

use CorelixIo\Platform\Support\PlaintextSecret;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Secrets at rest (COR-50, companion to upstream's encrypt_plaintext_secrets).
 *
 * Every column below is read through an `encrypted` cast. Rows written before the cast existed (or by
 * a raw insert) hold plaintext, which makes the model throw a DecryptException on read. This migration
 * encrypts them in place and is safe to run again (already-encrypted values are skipped).
 *
 * clusters.settings was created as a `json` column, but the `encrypted:array` cast stores a base64
 * string there, which PostgreSQL and MySQL reject as invalid JSON. It becomes `text` first.
 *
 * A JSON column holding neither ciphertext nor valid JSON is left as is and logged as a warning
 * (table, id and column only, never the value): the model will throw a DecryptException on it until
 * an operator fixes the row by hand (COR-133).
 *
 * APP_KEY rotation: "already encrypted" means "decrypts with APP_KEY or one of APP_PREVIOUS_KEYS".
 * If APP_KEY was rotated, set APP_PREVIOUS_KEYS to the old key(s) BEFORE this migration runs.
 * Otherwise ciphertext sealed with the old key looks like plaintext and is encrypted a second time;
 * the model then reads back the old ciphertext instead of the secret. Upstream's
 * encrypt_plaintext_secrets migration behaves the same way. See docs/runbooks/coolify-upgrade.md.
 */
return new class extends Migration
{
    /** @var array<string, array<string, bool>> table => [column => isJson] */
    private const COLUMNS = [
        's3_storages' => ['encryption_password' => false, 'encryption_salt' => false],
        'custom_template_sources' => ['auth_token' => false],
        'docker_registries' => ['credentials' => true],
        'dns_providers' => ['credentials' => true],
        'cloudflare_tunnels' => ['credentials' => true],
        'clusters' => ['settings' => true],
        'swarm_configs' => ['data' => false],
    ];

    public function up(): void
    {
        if (Schema::hasTable('clusters') && Schema::hasColumn('clusters', 'settings')
            && ! in_array(strtolower((string) Schema::getColumnType('clusters', 'settings')), ['text', 'longtext', 'mediumtext'], true)) {
            Schema::table('clusters', function (Blueprint $table) {
                $table->text('settings')->nullable()->change();
            });
        }

        foreach (self::COLUMNS as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = array_filter($columns, fn (string|bool $_, string $column) => Schema::hasColumn($table, $column), ARRAY_FILTER_USE_BOTH);
            if ($columns === []) {
                continue;
            }

            try {
                DB::table($table)->select(['id', ...array_keys($columns)])->orderBy('id')->chunkById(100, function ($rows) use ($table, $columns) {
                    foreach ($rows as $row) {
                        $updates = [];
                        foreach ($columns as $column => $isJson) {
                            $plaintext = PlaintextSecret::toEncrypt($row->{$column}, $isJson);
                            if ($plaintext !== null) {
                                $updates[$column] = Crypt::encryptString($plaintext);
                            } elseif ($isJson && PlaintextSecret::isUnreadable($row->{$column})) {
                                Log::warning("Corelix: {$table}.{$column} on id {$row->id} holds neither ciphertext nor valid JSON; left unchanged. Reads will fail until the row is fixed by hand.");
                            }
                        }
                        if ($updates !== []) {
                            DB::table($table)->where('id', $row->id)->update($updates);
                        }
                    }
                });
            } catch (Throwable $e) {
                Log::error("Corelix: encrypting plaintext credentials in {$table} failed: ".$e->getMessage());
                throw $e;
            }
        }
    }

    public function down(): void
    {
        // Encryption is not reversed: leaving secrets encrypted is always safe, and the casts read both.
    }
};
