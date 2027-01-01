<?php
declare(strict_types=1);

namespace Organilog;

/** Only an explicit update request can contact GitHub. Catalog and health reads stay local. */
final class UpdateCheck
{
    private const URL = 'https://github.com/BullsEye72/organilog-api-gateway/releases/latest/download/organilog-updates.json';

    public function __construct(
        private bool $enabled,
        private string $cache = ORGANILOG_VAR . '/updates.json',
        private string $versionFile = ORGANILOG_ROOT . '/data/VERSION',
        private ?\Closure $download = null,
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
            if (!isset($cache['manifest'])) {
                $result['status'] = 'unavailable';
                return $result;
            }
            return ReleaseManifest::compare($version, $catalog->all(), $cache['manifest']) + $result;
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
        // Keep the network wait outside the JSON lock so normal reads never wait for GitHub.
        $lock = @fopen($this->cache . '.refresh.lock', 'c+b');
        if (!$lock) return ['status' => 'unavailable'] + $this->snapshot($catalog);
        try {
            $acquired = flock($lock, LOCK_EX | LOCK_NB);
            $current = $this->snapshot($catalog);
            if (!$acquired) return ['checking' => true] + $current;
            if (!$force && !$current['check_due']) return $current;
            try {
                $raw = ($this->download ?? self::fetch(...))();
                if (strlen($raw) > ReleaseManifest::MAX_BYTES) throw new \RuntimeException('Manifest too large.');
                $manifest = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                ReleaseManifest::validate($manifest);
            } catch (\Throwable) {
                $manifest = null;
            }
            $record = ['checked_at' => time(), 'manifest' => $manifest];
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

    private static function fetch(): string
    {
        $body = '';
        $handle = curl_init(self::URL);
        curl_setopt_array($handle, [
            CURLOPT_USERAGENT => 'Organilog-Gateway-Update-Check',
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > ReleaseManifest::MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!curl_exec($handle) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new \RuntimeException('Release download unavailable.');
        }
        return $body;
    }
}
