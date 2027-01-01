<?php
declare(strict_types=1);

use Organilog\ReleaseDownload;
use Organilog\ReleaseManifest;

// A fake transport records each destination before returning an HTTP response.
$releaseUrl = 'https://github.com/BullsEye72/organilog-api-gateway/releases/download/v1.1.0/organilog-updates.json';
$assetUrl = 'https://release-assets.githubusercontent.com/github-production-release-asset/1440991874/abc-def?sig=example%2Btest&token=fixture';
$calls = [];
$body = ReleaseDownload::fetch(static function ($url, $timeout, $remaining) use (&$calls, $releaseUrl, $assetUrl) {
    $calls[] = $url;
    check($timeout > 0 && $timeout <= 8000, 'Redirects share one timeout.');
    check($remaining === ReleaseManifest::MAX_BYTES - (count($calls) - 1), 'Redirect bodies count against the size limit.');
    return match (count($calls)) {
        1 => [302, 'a', $releaseUrl],
        2 => [302, 'b', $assetUrl],
        3 => [200, 'final', null],
    };
});
check($body === 'final' && array_slice($calls, 1) === [$releaseUrl, $assetUrl], 'Follow the known release chain.');
foreach ([
    'http://github.com/BullsEye72/organilog-api-gateway/releases/download/v1.1.0/organilog-updates.json',
    'https://example.org/manifest.json',
    str_replace('github.com/', 'github.com.example.org/', $releaseUrl),
    str_replace('github.com/', 'github.com:444/', $releaseUrl),
    str_replace('github.com/', 'user@github.com/', $releaseUrl),
    str_replace('BullsEye72', 'another-owner', $releaseUrl),
    str_replace('1440991874', '999', $assetUrl),
    $assetUrl . '#fragment',
] as $destination) {
    $calls = [];
    try {
        ReleaseDownload::fetch(static function ($url) use ($destination, &$calls) {
            $calls[] = $url;
            return [302, '', $destination];
        });
        $rejected = false;
    } catch (RuntimeException) {
        $rejected = true;
    }
    check($rejected && count($calls) === 1, 'Reject unexpected destinations before connecting.');
}
$count = 0;
try {
    ReleaseDownload::fetch(static function ($url) use (&$count) {
        $count++;
        return [302, '', $url];
    });
} catch (RuntimeException) {}
check($count === 4, 'Follow at most three redirects.');
