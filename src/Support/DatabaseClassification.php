<?php

namespace CorelixIo\Platform\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Yaml\Yaml;

/**
 * Enhanced Database Classification (ADR-0004 Area 3, E1 approved by the board 2026-12-09).
 *
 * Upstream classifies a compose service as a ServiceDatabase or ServiceApplication with
 * isDatabaseImage($image, $service). The docker.php overlay calls into this class so that every
 * upstream caller (serviceParser, applicationParser, ApplicationsController, Domains,
 * ApplicationPreview) honours:
 *  - an explicit `coolify.database` label (true/false) on the service;
 *  - the extra image list in config('corelix-platform.extra_database_images').
 *
 * A `# type: database|application` header in the leading comment block of a compose file applies
 * to every service in it. YAML parsing drops comments, so the Service saving observer turns the
 * header into `coolify.database` labels in docker_compose_raw before parse() runs.
 */
final class DatabaseClassification
{
    public const FEATURE = 'ENHANCED_DATABASE_CLASSIFICATION';

    public const LABEL = 'coolify.database';

    public static function enabled(): bool
    {
        return Feature::enabled(self::FEATURE);
    }

    /** @return list<string> */
    public static function extraImages(): array
    {
        $images = function_exists('config') ? config('corelix-platform.extra_database_images', []) : [];

        return array_values(array_filter(
            array_map(fn ($image) => is_string($image) ? trim($image) : '', (array) $images),
            fn (string $image) => $image !== ''
        ));
    }

    /**
     * Same matching rule as upstream's DATABASE_DOCKER_IMAGES loop: compare base names, so
     * `ghcr.io/acme/qdrant` matches the `qdrant/qdrant` entry.
     */
    public static function matchesExtraImage(string $baseImageName): bool
    {
        foreach (self::extraImages() as $pattern) {
            $patternBase = str_contains($pattern, '/') ? substr($pattern, strrpos($pattern, '/') + 1) : $pattern;
            if ($patternBase === $baseImageName) {
                return true;
            }
        }

        return false;
    }

    /**
     * The explicit `coolify.database` label on a compose service: true, false, or null when the
     * label is absent or not a boolean. Accepts map (`coolify.database: true`) and list
     * (`- coolify.database=true`) forms.
     */
    public static function labelOverride(?array $serviceConfig): ?bool
    {
        $labels = $serviceConfig['labels'] ?? null;
        if (! is_array($labels)) {
            return null;
        }

        foreach ($labels as $key => $value) {
            if (is_string($key) && strtolower(trim($key)) === self::LABEL) {
                return self::toBool($value);
            }
            if (is_int($key) && is_string($value)) {
                [$listKey, $listValue] = array_pad(explode('=', $value, 2), 2, null);
                if (strtolower(trim($listKey)) === self::LABEL && $listValue !== null) {
                    return self::toBool($listValue);
                }
            }
        }

        return null;
    }

    /**
     * `database`, `application` or null, read from the leading comment block only (the same
     * `# key: value` header format as Coolify's service templates). A comment further down the
     * file is not a header.
     */
    public static function headerType(string $raw): ?string
    {
        $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);

        foreach (preg_split('/\R/', $raw) as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (! str_starts_with($trimmed, '#')) {
                return null;
            }
            if (preg_match('/^#(?<key>.*):(?<value>.*)$/U', $trimmed, $m) && strtolower(trim($m['key'])) === 'type') {
                $type = strtolower(trim($m['value']));

                return in_array($type, ['database', 'application'], true) ? $type : null;
            }
        }

        return null;
    }

    /**
     * Turn a `# type:` header into a `coolify.database` label on every service that has no
     * explicit label. Returns the new compose, or null when nothing changes. Comments are kept:
     * the label is inserted line by line, and the result is used only if it parses to exactly the
     * expected document. Otherwise the expected document is dumped, with the leading comment block
     * kept so the header survives.
     */
    public static function applyHeaderLabels(string $raw): ?string
    {
        if (! self::enabled()) {
            return null;
        }

        $type = self::headerType($raw);
        if ($type === null) {
            return null;
        }

        try {
            $document = self::parse($raw);
        } catch (\Throwable) {
            return null;
        }

        $services = is_array($document) ? ($document['services'] ?? null) : null;
        if (! is_array($services)) {
            return null;
        }

        $value = $type === 'database' ? 'true' : 'false';
        $targets = [];
        foreach ($services as $name => $service) {
            if (! is_array($service) || self::hasLabel($service)) {
                continue;
            }
            $targets[(string) $name] = true;
            $labels = $service['labels'] ?? [];
            if (is_array($labels) && array_is_list($labels) && $labels !== []) {
                array_unshift($labels, self::LABEL.'='.$value);
            } else {
                $labels = [self::LABEL => $value] + (is_array($labels) ? $labels : []);
            }
            $document['services'][$name]['labels'] = $labels;
        }

        if ($targets === []) {
            return null;
        }

        $candidate = self::insertLabelLines($raw, $targets, $value);
        if ($candidate !== null) {
            try {
                if (self::normalize(self::parse($candidate)) === self::normalize($document)) {
                    return $candidate;
                }
            } catch (\Throwable) {
                // Fall through to the dump.
            }
        }

        return self::leadingComments($raw).Yaml::dump($document, 10, 2);
    }

    /**
     * Service saving observer. The header classifies a Service when it is created: it is applied
     * only while the Service has no parts yet (create flows save the raw compose before parse()).
     * Upstream resolveServicePart() keeps an existing part's type whatever isDatabaseImage() says,
     * so a label added later would only flip $isDatabase and strip an app part's domain and proxy
     * labels. Once written, the labels are ordinary explicit labels; a later header edit does not
     * change them. Never throws; a failure leaves the compose as the user wrote it.
     */
    public static function applyToService(Model $service): void
    {
        $raw = $service->getAttribute('docker_compose_raw');
        if (! is_string($raw) || $raw === '' || self::headerType($raw) === null) {
            return;
        }

        try {
            if (self::hasServiceParts($service)) {
                return;
            }

            $rewritten = self::applyHeaderLabels($raw);
            if ($rewritten !== null) {
                $service->setAttribute('docker_compose_raw', $rewritten);
            }
        } catch (\Throwable $e) {
            Log::warning('DatabaseClassification: could not apply # type: header: '.$e->getMessage());
        }
    }

    private static function hasServiceParts(Model $service): bool
    {
        if (! $service->exists) {
            return false;
        }

        foreach (['applications', 'databases'] as $relation) {
            if (method_exists($service, $relation) && $service->{$relation}()->exists()) {
                return true;
            }
        }

        return false;
    }

    private static function toBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (! is_scalar($value)) {
            return null;
        }

        return filter_var(trim((string) $value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    private static function hasLabel(array $service): bool
    {
        $labels = $service['labels'] ?? null;
        if (! is_array($labels)) {
            return false;
        }
        foreach ($labels as $key => $value) {
            if (is_string($key) && strtolower(trim($key)) === self::LABEL) {
                return true;
            }
            if (is_int($key) && is_string($value) && strtolower(trim(explode('=', $value, 2)[0])) === self::LABEL) {
                return true;
            }
        }

        return false;
    }

    private static function parse(string $raw): mixed
    {
        return function_exists('parseDockerComposeYaml') ? parseDockerComposeYaml($raw) : Yaml::parse($raw);
    }

    /**
     * Insert the label under each target service of a block-style compose. Returns null when the
     * layout is not one this line edit handles (the caller then dumps instead).
     *
     * @param  array<string, true>  $targets
     */
    private static function insertLabelLines(string $raw, array $targets, string $value): ?string
    {
        $lines = preg_split('/(?<=\n)/', $raw);
        $count = count($lines);
        $text = fn (int $i): string => rtrim($lines[$i], "\r\n");
        $isContent = fn (int $i): bool => trim($text($i)) !== '' && ! str_starts_with(ltrim($text($i)), '#');
        $indent = fn (int $i): int => strspn($text($i), ' ');
        $eol = str_contains($raw, "\r\n") ? "\r\n" : "\n";

        $servicesLine = null;
        for ($i = 0; $i < $count; $i++) {
            if ($isContent($i) && $indent($i) === 0 && preg_match('/^services\s*:\s*(#.*)?$/', $text($i))) {
                $servicesLine = $i;
                break;
            }
        }
        if ($servicesLine === null) {
            return null;
        }

        $inserts = [];
        $serviceIndent = null;
        for ($i = $servicesLine + 1; $i < $count; $i++) {
            if (! $isContent($i)) {
                continue;
            }
            $lineIndent = $indent($i);
            if ($lineIndent === 0) {
                break;
            }
            $serviceIndent ??= $lineIndent;
            if ($lineIndent !== $serviceIndent) {
                continue;
            }
            if (! preg_match('/^\s*("[^"]+"|\'[^\']+\'|[^\s:#][^:#]*?)\s*:\s*(#.*)?$/', $text($i), $m)) {
                return null;
            }
            $name = trim($m[1], "\"'");
            if (! isset($targets[$name])) {
                continue;
            }

            // Child lines of this service.
            $childIndent = null;
            $labelsLine = null;
            for ($j = $i + 1; $j < $count; $j++) {
                if (! $isContent($j)) {
                    continue;
                }
                if ($indent($j) <= $serviceIndent) {
                    break;
                }
                $childIndent ??= $indent($j);
                if ($indent($j) === $childIndent && preg_match('/^\s*labels\s*:(.*)$/', $text($j), $lm)) {
                    $rest = trim($lm[1]);
                    if ($rest !== '' && ! str_starts_with($rest, '#')) {
                        return null; // inline labels: [..] / {..}
                    }
                    $labelsLine = $j;
                    break;
                }
            }
            if ($childIndent === null) {
                return null;
            }

            if ($labelsLine === null) {
                $step = $childIndent - $serviceIndent;
                $inserts[$i][] = str_repeat(' ', $childIndent).'labels:'.$eol
                    .str_repeat(' ', $childIndent + $step).self::LABEL.": '{$value}'".$eol;

                continue;
            }

            $first = null;
            for ($k = $labelsLine + 1; $k < $count; $k++) {
                if ($isContent($k)) {
                    $first = $k;
                    break;
                }
            }
            if ($first === null || $indent($first) < $childIndent) {
                return null;
            }
            $itemIndent = $indent($first);
            $isList = str_starts_with(ltrim($text($first)), '-');
            if (! $isList && $itemIndent === $childIndent) {
                return null; // labels: with an empty value
            }
            $inserts[$labelsLine][] = $isList
                ? str_repeat(' ', $itemIndent).'- '.self::LABEL.'='.$value.$eol
                : str_repeat(' ', $itemIndent).self::LABEL.": '{$value}'".$eol;
        }

        if (count($inserts) !== count($targets)) {
            return null;
        }

        $out = '';
        foreach ($lines as $i => $line) {
            if (isset($inserts[$i]) && ! str_ends_with($line, "\n")) {
                $line .= $eol;
            }
            $out .= $line.implode('', $inserts[$i] ?? []);
        }

        return $out;
    }

    private static function leadingComments(string $raw): string
    {
        $out = '';
        foreach (preg_split('/(?<=\n)/', $raw) as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && ! str_starts_with($trimmed, '#')) {
                break;
            }
            $out .= rtrim($line, "\r\n")."\n";
        }

        return $out;
    }

    private static function normalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn ($v) => self::normalize($v), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
