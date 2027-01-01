<?php
declare(strict_types=1);

// Build-time only. Reconstruct the signed payload from the archived catalog and exact commit.
require __DIR__ . '/../../src/bootstrap.php';

use Organilog\ReleaseManifest;
use Organilog\SignedManifest;

[, $archive, $version, $output, $commit, $signature] = $argv;
$zip = new ZipArchive();
if ($zip->open($archive) !== true) throw new RuntimeException('Cannot open release ZIP.');
$catalog = json_decode($zip->getFromName('organilog/data/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
if ($version === 'dev') {
    // PR artifacts never have access to a signing key and cannot be consumed as trusted updates.
    $json = json_encode(ReleaseManifest::build('dev', $catalog), JSON_THROW_ON_ERROR) . "\n";
} else {
    $payload = SignedManifest::payload($version, $commit, $catalog);
    $json = SignedManifest::envelope($payload, $signature);
    SignedManifest::verify($json, $zip->getFromName('organilog/data/manifest-signing.pub'));
}
if (strlen($json) > ReleaseManifest::MAX_BYTES) throw new RuntimeException('Release manifest too large.');
if (!$zip->addFromString('organilog/data/VERSION', $version . "\n") || !$zip->close()
    || file_put_contents($output, $json) !== strlen($json)) {
    throw new RuntimeException('Cannot write release metadata.');
}
