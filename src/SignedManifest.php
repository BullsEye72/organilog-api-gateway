<?php
declare(strict_types=1);

namespace Organilog;

/** The exact payload bytes are signed locally. Only the public key ships in the gateway. */
final class SignedManifest
{
    private const PROJECT = 'BullsEye72/organilog-api-gateway';

    public static function payload(string $version, string $commit, array $catalog): string
    {
        $manifest = ReleaseManifest::build($version, $catalog);
        ReleaseManifest::validate($manifest);
        if (!preg_match('/^[a-f0-9]{40}$/D', $commit)) throw new \RuntimeException('Invalid release commit.');
        return json_encode(['project' => self::PROJECT, 'commit' => $commit, 'manifest' => $manifest],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    public static function envelope(string $payload, string $signature): string
    {
        return json_encode(['payload' => base64_encode($payload), 'signature' => $signature],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function verify(string $raw, string $publicKey): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || strlen($raw) > ReleaseManifest::MAX_BYTES) {
            throw new \RuntimeException('Manifest verification unavailable.');
        }
        $envelope = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        $payload = base64_decode($envelope['payload'] ?? '', true);
        $signature = base64_decode($envelope['signature'] ?? '', true);
        $key = base64_decode(trim($publicKey), true);
        if (!$payload || !$signature || !$key || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !sodium_crypto_sign_verify_detached($signature, $payload, $key)) {
            throw new \RuntimeException('Invalid release signature.');
        }
        $data = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        if (($data['project'] ?? null) !== self::PROJECT || !preg_match('/^[a-f0-9]{40}$/D', $data['commit'] ?? '')) {
            throw new \RuntimeException('Unexpected release identity.');
        }
        ReleaseManifest::validate($data['manifest'] ?? null);
        return $data['manifest'];
    }
}
