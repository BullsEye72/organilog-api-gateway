<?php
declare(strict_types=1);

// Build-time only. Read the actual archived catalog, never a working tree or instance configuration.
require __DIR__ . '/../../src/ReleaseManifest.php';

use Organilog\ReleaseManifest;

[, $archive, $version, $output] = $argv;
$zip = new ZipArchive();
if ($zip->open($archive) !== true) throw new RuntimeException('Cannot open release ZIP.');
$catalog = json_decode($zip->getFromName('organilog/data/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
$manifest = ReleaseManifest::build($version, $catalog);
ReleaseManifest::validate($version === 'dev' ? ['version' => 'v0.0.0'] + $manifest : $manifest);
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
if (strlen($json) > ReleaseManifest::MAX_BYTES) throw new RuntimeException('Release manifest too large.');
if (!$zip->addFromString('organilog/data/VERSION', $version . "\n") || !$zip->close()
    || file_put_contents($output, $json) !== strlen($json)) {
    throw new RuntimeException('Cannot write release metadata.');
}
