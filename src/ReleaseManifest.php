<?php
declare(strict_types=1);

namespace Organilog;

/** Shared by the release packager and the installed gateway. No samples or descriptions leave the server. */
final class ReleaseManifest
{
    public const MAX_BYTES = 524288;

    public static function isVersion(mixed $value): bool
    {
        return is_string($value) && preg_match('/^v\d{1,9}\.\d{1,9}\.\d{1,9}$/D', $value) === 1;
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        return array_map(self::canonical(...), $value);
    }

    private static function fingerprint(array $value): string
    {
        return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR));
    }

    public static function build(string $version, array $catalog): array
    {
        $routes = [];
        foreach ($catalog['endpoints'] as $endpoint) {
            $id = $endpoint['id'];
            if (isset($routes[$id])) throw new \RuntimeException('Duplicate route in release catalog.');
            $routes[$id] = self::fingerprint($endpoint);
        }
        ksort($routes);
        $generated = $catalog['generated_at'];
        unset($catalog['endpoints'], $catalog['generated_at']);
        return [
            'schema' => 1, 'version' => $version, 'generated_at' => $generated,
            'metadata' => self::fingerprint($catalog), 'routes' => $routes,
        ];
    }

    public static function validate(mixed $manifest): void
    {
        $hash = static fn ($value) => is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value);
        if (!is_array($manifest) || ($manifest['schema'] ?? null) !== 1
            || !self::isVersion($manifest['version'] ?? null)
            || !is_string($manifest['generated_at'] ?? null) || !strtotime($manifest['generated_at'])
            || !$hash($manifest['metadata'] ?? null)
            || !is_array($manifest['routes'] ?? null) || !$manifest['routes']) {
            throw new \RuntimeException('Invalid release manifest.');
        }
        foreach ($manifest['routes'] as $id => $digest) {
            if (!is_string($id) || !preg_match('#^[a-z_]+(?:/[a-z_]+)?$#D', $id) || !$hash($digest)) {
                throw new \RuntimeException('Invalid release route.');
            }
        }
    }

    public static function compare(?string $version, array $catalog, array $latest): array
    {
        self::validate($latest);
        $local = self::build($version ?? 'dev', $catalog);
        $newer = $version === null ? null : version_compare(substr($latest['version'], 1), substr($version, 1), '>');
        $diff = null;
        // A checkout may be ahead of the latest release. Never recommend rolling it back.
        if ($newer !== false && strtotime($latest['generated_at']) >= strtotime($local['generated_at'])) {
            $old = $local['routes'];
            $new = $latest['routes'];
            $added = array_keys(array_diff_key($new, $old));
            $removed = array_keys(array_diff_key($old, $new));
            $changed = array_keys(array_diff_assoc(array_intersect_key($new, $old), $old));
            $metadata = $local['metadata'] !== $latest['metadata'];
            if ($added || $removed || $changed || $metadata) {
                $diff = [
                    'installed_count' => count($old), 'latest_count' => count($new),
                    'added' => $added, 'removed' => $removed, 'changed' => $changed,
                    'metadata_changed' => $metadata,
                ];
            }
        }
        return [
            'status' => $newer || $diff ? 'available' : ($version === null ? 'development' : 'current'),
            'latest_version' => $latest['version'], 'gateway_update' => $newer, 'catalog_update' => $diff,
        ];
    }
}
