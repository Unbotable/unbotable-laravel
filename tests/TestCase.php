<?php

namespace Unbotable\Laravel\Tests;

use Illuminate\Support\Facades\Cache;
use Orchestra\Testbench\TestCase as Orchestra;
use Unbotable\Laravel\UnbotableServiceProvider;

abstract class TestCase extends Orchestra
{
    /** Ed25519 secret key used to sign test tokens. */
    protected string $secretKey;

    /** Matching public key, hex-encoded (what the service would publish). */
    protected string $publicKeyHex;

    protected function setUp(): void
    {
        parent::setUp();

        $keypair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keypair);
        $this->publicKeyHex = bin2hex(sodium_crypto_sign_publickey($keypair));

        // Prime the cached public key so TokenValidator verifies without HTTP.
        Cache::put('unbotable.public_key', $this->publicKeyHex, 3600);
    }

    protected function getPackageProviders($app): array
    {
        return [UnbotableServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('unbotable.url', 'https://unbotable.test');
    }

    /**
     * Mint a signed token (`base64url(payload).base64url(sig)`) with the test
     * key — the same shape the Unbotable service issues.
     *
     * @param  array<string, mixed>  $claims  overrides merged into the payload
     */
    protected function mintToken(array $claims = []): string
    {
        $payload = array_merge([
            'hash' => str_repeat('a', 64),
            'score' => 0,
            'verdict' => 'pass',
            'jti' => bin2hex(random_bytes(16)),
            'iat' => time(),
            'exp' => time() + 300,
        ], $claims);

        $encodedPayload = $this->base64url((string) json_encode($payload));
        $signature = sodium_crypto_sign_detached($encodedPayload, $this->secretKey);

        return $encodedPayload.'.'.$this->base64url($signature);
    }

    protected function base64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** Brute-force a proof-of-work solution for a challenge (keep difficulty low in tests). */
    protected function solvePow(string $nonce, int $difficulty, string $algorithm = 'sha256'): string
    {
        $prefix = str_repeat('0', $difficulty * 2);
        for ($i = 0; ; $i++) {
            $solution = (string) $i;
            if (str_starts_with(hash($algorithm, $nonce.$solution), $prefix)) {
                return $solution;
            }
        }
    }
}
