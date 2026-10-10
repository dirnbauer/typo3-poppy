<?php
declare(strict_types=1);

namespace Webconsulting\Poppy\Demo;

use Firebase\JWT\JWT;
use TYPO3\CMS\Core\Core\Environment;
use Webconsulting\Poppy\Security\ProofVerifier;

/** Optional lab caller. Its signing key never leaves TYPO3's private runtime directory. */
final class Identity
{
    /** @return array{keys: list<array<string, string>>} */
    public function jwks(): array
    {
        return ['keys' => [$this->read()['public']]];
    }

    /** @return array{client_id: string, client_assertion: string, assertion: string} */
    public function assertions(string $origin, string $user): array
    {
        $identity = $this->read();
        $client = $origin . '/poppy/demo/agent.json';
        $claims = static fn(string $subject): array => [
            'iss' => $client, 'sub' => $subject, 'aud' => $origin . '/poppy/token',
            'iat' => time(), 'exp' => time() + 60, 'jti' => ProofVerifier::base64url(random_bytes(24)),
        ];
        return [
            'client_id' => $client,
            'client_assertion' => JWT::encode($claims($client), $identity['private'], 'ES256', 'playground-1'),
            'assertion' => JWT::encode($claims($user), $identity['private'], 'ES256', 'playground-1'),
        ];
    }

    /** @return array{private: string, public: array<string, string>} */
    private function read(): array
    {
        $directory = Environment::getVarPath() . '/poppy';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot initialize the Poppy caller.');
        }
        $lock = fopen($directory . '/identity.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Cannot lock the Poppy caller identity.');
        }
        try {
            $path = $directory . '/identity.json';
            if (!is_file($path)) {
                $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
                if ($key === false || !openssl_pkey_export($key, $private)) {
                    throw new \RuntimeException('Cannot generate the Poppy caller identity.');
                }
                $details = openssl_pkey_get_details($key);
                if ($details === false || !isset($details['ec'])) {
                    throw new \RuntimeException('Cannot read the Poppy caller public key.');
                }
                $ec = $details['ec'];
                $identity = ['private' => $private, 'public' => [
                    'kty' => 'EC', 'crv' => 'P-256', 'alg' => 'ES256', 'kid' => 'playground-1', 'use' => 'sig',
                    'x' => ProofVerifier::base64url($ec['x']), 'y' => ProofVerifier::base64url($ec['y']),
                ]];
                $temporary = $path . '.tmp';
                $file = fopen($temporary, 'w');
                if ($file === false) { throw new \RuntimeException('Cannot save the Poppy caller identity.'); }
                chmod($temporary, 0600);
                fwrite($file, json_encode($identity, JSON_THROW_ON_ERROR));
                fclose($file);
                rename($temporary, $path);
            }
            $json = file_get_contents($path);
            if ($json === false) { throw new \RuntimeException('Cannot read the Poppy caller identity.'); }
            return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
