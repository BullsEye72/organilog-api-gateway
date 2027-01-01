<?php
declare(strict_types=1);

// Maintainer CLI only. Keep the private seed in memory for one local signing operation.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../../src/bootstrap.php';

use Organilog\SignedManifest;

[$script, $version, $commit] = $argv;
$seed = base64_decode(trim(fgets(STDIN)), true);
if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) exit(1);
$pair = sodium_crypto_sign_seed_keypair($seed);
sodium_memzero($seed);
$public = base64_encode(sodium_crypto_sign_publickey($pair));
if ($version === 'public') {
    echo $public, PHP_EOL;
    exit;
}
if ($public !== trim(file_get_contents(ORGANILOG_ROOT . '/data/manifest-signing.pub'))) {
    throw new RuntimeException('Signing key does not match the bundled public key.');
}
$payload = SignedManifest::payload($version, $commit, (new Organilog\Catalog())->all());
$secret = sodium_crypto_sign_secretkey($pair);
sodium_memzero($pair);
echo base64_encode(sodium_crypto_sign_detached($payload, $secret)), PHP_EOL;
sodium_memzero($secret);
