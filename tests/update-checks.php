<?php
declare(strict_types=1);

use Organilog\Catalog;
use Organilog\ReleaseManifest;
use Organilog\UpdateCheck;

// Included by run.php while both admin and integration keys are available.
[$status, $catalogReply] = request($base, '/v1/catalog', $key);
check($catalogReply['updates']['status'] === 'unchecked' && !file_exists($root . '/var/updates.json'),
    'Reading the catalog must not contact GitHub.');
foreach (['/v1/updates', '/v1/admin/updates/check'] as $path) {
    [$status] = request($base, $path, null, $path === '/v1/updates' ? 'GET' : 'POST');
    check($status === 401, 'Update metadata requires authentication.');
}
[$status, $publicInfo] = request($base, '/v1/');
check(!isset($publicInfo['updates']) && !isset($publicInfo['installed_version']) && $publicInfo['version'] === 1,
    'The public API version must remain independent of releases.');
[$status] = request($base, '/v1/admin/updates/check', $key, 'POST');
check($status === 403, 'Integration keys cannot force a check.');
[$status] = request($base, '/v1/admin/updates/check', $admin);
check($status === 405, 'A forced check requires POST.');
[$status] = request($base, '/v1/updates', $key, 'POST');
check($status === 405, 'The daily check only accepts GET.');

$versionFile = $root . '/data/VERSION';
$cache = $root . '/var/updates.json';
$catalog = new Catalog($root . '/data/catalog.json');
$local = $catalog->all();
$reordered = $local;
$reordered['endpoints'] = array_reverse(array_map(static fn ($ep) => array_reverse($ep, true), $local['endpoints']));
$reordered['generated_at'] = '2099-01-01T00:00:00.000Z';
$manifest = ReleaseManifest::build('v1.10.0', $reordered);
$versionOnly = ReleaseManifest::compare('v1.9.9', $local, $manifest);
check($versionOnly['gateway_update'] && $versionOnly['catalog_update'] === null,
    'Compare numeric versions and ignore ordering and timestamps.');
check(ReleaseManifest::compare(null, $local, $manifest)['status'] === 'development', 'Source builds have no release version.');
check(ReleaseManifest::compare('v1.10.0', $local, $manifest)['status'] === 'current', 'Matching versions are current.');

$manifest['routes']['demo/read_all'] = hash('sha256', 'fixture');
$manifest['routes']['issue/read_all'] = hash('sha256', 'updated');
unset($manifest['routes']['client/read_all']);
check(ReleaseManifest::compare('v2.0.0', $local, $manifest)['catalog_update'] === null, 'Never suggest downgrading.');
check(ReleaseManifest::compare(null, $local, $manifest)['catalog_update']['added'] === ['demo/read_all'],
    'An unversioned checkout can still detect newer routes.');
file_put_contents($versionFile, "v1.9.9\n");
$fetches = 0;
$download = static function () use (&$fetches, &$manifest): string {
    $fetches++;
    return json_encode($manifest, JSON_THROW_ON_ERROR);
};
$checker = new UpdateCheck(true, $cache, $versionFile, $download);
$disabled = new UpdateCheck(false, $cache, $versionFile, $download);
check($disabled->check($catalog, true)['status'] === 'disabled' && !$fetches, 'Disabled checks never connect.');
$summary = $checker->check($catalog, false);
check($summary['gateway_update'] && $summary['latest_version'] === 'v1.10.0'
    && $summary['catalog_update']['added'] === ['demo/read_all']
    && $summary['catalog_update']['removed'] === ['client/read_all']
    && $summary['catalog_update']['changed'] === ['issue/read_all'], 'Diff must include same-count route changes.');
check($checker->check($catalog, false) === $summary && $fetches === 1, 'Daily checks reuse cached results.');
foreach ([$key, $admin] as $credential) {
    foreach (['/v1/updates?force=1', '/v1/catalog'] as $path) {
        [$status, $reply] = request($base, $path, $credential);
        check($status === 200 && $reply['updates'] === $summary, 'All authenticated users see the same cached summary.');
    }
}
$record = json_decode(file_get_contents($cache), true);
$record['checked_at'] -= 86401;
file_put_contents($cache, json_encode($record));
check($checker->snapshot($catalog)['check_due'] && $fetches === 1, 'Expired metadata stays local until a check.');
$checker->check($catalog, false);
check($fetches === 2, 'The next daily check refreshes expired metadata.');
$checker->check($catalog, true);
check($fetches === 3, 'Forced checks bypass the shared cache.');
file_put_contents($cache, '{broken');
[$status, $reply] = request($base, '/v1/catalog', $key);
check($status === 200 && $reply['updates']['status'] === 'unavailable', 'Corrupt update metadata cannot block the API.');
check($checker->check($catalog, false)['status'] === 'available', 'Refresh repairs a corrupt cache.');
foreach (['{', '{"schema":1}', str_repeat('x', ReleaseManifest::MAX_BYTES + 1),
    json_encode(['version' => 'https://invalid.example'] + $manifest),
    json_encode(['routes' => ['<html>' => hash('sha256', '')]] + $manifest)] as $bad) {
    $broken = new UpdateCheck(true, $cache, $versionFile, static fn () => $bad);
    check($broken->check($catalog, true)['status'] === 'unavailable', 'Reject invalid release data.');
}
$down = new UpdateCheck(true, $cache, $versionFile, static fn () => throw new RuntimeException('fixture outage'));
check($down->check($catalog, true)['status'] === 'unavailable' && !$down->snapshot($catalog)['check_due'],
    'Download failures get a cooldown, never a false all-clear.');
check(file_get_contents($root . '/data/catalog.json') === file_get_contents(ORGANILOG_ROOT . '/data/catalog.json'),
    'Updates never modify the allowlist.');
