<?php
declare(strict_types=1);

namespace Organilog;

/** Fetch only this repository's manifest, checking each destination before making the request. */
final class ReleaseDownload
{
    private const URL = 'https://github.com/BullsEye72/organilog-api-gateway/releases/latest/download/organilog-updates.json';

    private static function allowed(string $url): bool
    {
        // Match the entire URL to keep authority parsing identical for validation and transport.
        return $url === self::URL
            || preg_match('~\Ahttps://github\.com/BullsEye72/organilog-api-gateway/releases/download/v[0-9]+\.[0-9]+\.[0-9]+/organilog-updates\.json\z~', $url)
            || preg_match('~\Ahttps://release-assets\.githubusercontent\.com/github-production-release-asset/1440991874/[a-fA-F0-9-]+(?:\?[^\x00-\x20\x7f#\\\\]+)?\z~', $url);
    }

    public static function fetch(?\Closure $request = null): string
    {
        $request ??= self::request(...);
        $url = self::URL;
        $deadline = hrtime(true) + 8_000_000_000;
        $remaining = ReleaseManifest::MAX_BYTES;
        for ($hop = 0; $hop <= 3; $hop++) {
            $ms = (int) (($deadline - hrtime(true)) / 1_000_000);
            if ($ms <= 0 || !self::allowed($url)) break;
            [$status, $body, $next] = $request($url, $ms, $remaining);
            $remaining -= strlen($body);
            if ($remaining < 0) break;
            if ($status === 200) return $body;
            if (!in_array($status, [301, 302, 303, 307, 308], true) || !$next) break;
            $url = $next;
        }
        throw new \RuntimeException('Release download rejected.');
    }

    private static function request(string $url, int $timeout, int $limit): array
    {
        $body = '';
        $handle = curl_init($url);
        if (!curl_setopt_array($handle, [
            CURLOPT_USERAGENT => 'Organilog-Gateway-Update-Check',
            CURLOPT_CONNECTTIMEOUT_MS => min(3000, $timeout), CURLOPT_TIMEOUT_MS => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $limit): int {
                if (strlen($body) + strlen($chunk) > $limit) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]) || !curl_exec($handle)) {
            throw new \RuntimeException('Release download unavailable.');
        }
        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $body, curl_getinfo($handle, CURLINFO_REDIRECT_URL)];
    }
}
