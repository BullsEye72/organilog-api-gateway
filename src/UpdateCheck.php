<?php
declare(strict_types=1);

namespace Organilog;

/** Only an explicit update request can contact GitHub. Catalog and health reads stay local. */
final class UpdateCheck
{
    public function __construct(
        private bool $enabled,
        private string $cache = ORGANILOG_VAR . '/updates.json',
        private string $versionFile = ORGANILOG_ROOT . '/data/VERSION',
        private ?\Closure $download = null,
        private string $publicKeyFile = ORGANILOG_ROOT . '/data/manifest-signing.pub',
    ) {}

    private function version(): ?string
    {
        $value = trim((string) @file_get_contents($this->versionFile));
        return ReleaseManifest::isVersion($value) ? $value : null;
    }

    public function snapshot(Catalog $catalog): array
    {
        $version = $this->version();
        $result = [
            'installed_version' => $version, 'latest_version' => null, 'gateway_update' => null,
            'catalog_update' => null, 'checked_at' => null, 'check_due' => false,
            'status' => $this->enabled ? 'unchecked' : 'disabled',
        ];
        if (!$this->enabled) return $result;
        try {
            $cache = is_file($this->cache)
                ? json_decode((string) @file_get_contents($this->cache), true, 20, JSON_THROW_ON_ERROR)
                : [];
            $at = $cache['checked_at'] ?? 0;
            if (!is_int($at) || $at > time()) throw new \RuntimeException('Invalid cache time.');
            $result['check_due'] = $at + 86400 <= time();
            if (!$at) return $result;
            $result['checked_at'] = gmdate('c', $at);
            if (!array_key_exists('signed', $cache)) throw new \RuntimeException('Unsigned update cache.');
            if ($cache['signed'] === null) {
                $result['status'] = 'unavailable';
                return $result;
            }
            $manifest = $this->verify($cache['signed']);
            return ReleaseManifest::compare($version, $catalog->all(), $manifest) + $result;
        } catch (\Throwable) {
            // An optional cache must never break /v1/catalog or report a false all-clear.
            $result['status'] = 'unavailable';
            $result['check_due'] = true;
            return $result;
        }
    }

    public function check(Catalog $catalog, bool $force): array
    {
        if (!$this->enabled) return $this->snapshot($catalog);
        // The refresh lock only coordinates downloads. Snapshot reads never wait for GitHub.
        $lock = @fopen($this->cache . '.refresh.lock', 'c+b');
        if (!$lock) return ['status' => 'unavailable'] + $this->snapshot($catalog);
        try {
            $acquired = flock($lock, LOCK_EX | LOCK_NB);
            $current = $this->snapshot($catalog);
            if (!$acquired) return ['checking' => true] + $current;
            if (!$force && !$current['check_due']) return $current;
            try {
                if (!function_exists('sodium_crypto_sign_verify_detached')) throw new \RuntimeException('Sodium required.');
                $raw = ($this->download ?? ReleaseDownload::fetch(...))();
                $this->verify($raw);
            } catch (\Throwable) {
                $raw = null;
            }
            $record = ['checked_at' => time(), 'signed' => $raw];
            // This cache is disposable. Atomic replacement also repairs a corrupt cache.
            $tmp = $this->cache . '.tmp-' . bin2hex(random_bytes(8));
            $json = json_encode($record, JSON_THROW_ON_ERROR);
            try {
                if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $this->cache)) {
                    return ['status' => 'unavailable'] + $current;
                }
            } finally {
                if (is_file($tmp)) @unlink($tmp);
            }
            return $this->snapshot($catalog);
        } finally {
            fclose($lock);
        }
    }

    private function verify(string $raw): array
    {
        return SignedManifest::verify($raw, (string) @file_get_contents($this->publicKeyFile));
    }
}
