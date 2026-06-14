<?php

namespace Unbotable\Laravel\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class TokenValidator
{
    private const CACHE_KEY = 'unbotable.public_key';

    private const CACHE_TTL = 3600; // 1 hour

    public function __construct(private readonly string $unbotableUrl) {}

    /**
     * Verify a Unbotable token and return its payload, or null if invalid/expired.
     *
     * Verification flow:
     *   1. Try with the cached Ed25519 public key
     *   2. On failure, fetch the fresh public key from the Unbotable service
     *      (handles key rotation transparently — sites do nothing)
     *   3. Retry with the fresh key
     *   4. Cache the fresh key for next time
     *
     * @return array<string, mixed>|null the token's claims (hash, score, verdict, jti, iat, exp, …)
     */
    public function verify(string $token): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encodedPayload, $encodedSig] = $parts;

        $payload = $this->decodePayload($encodedPayload);
        if ($payload === null) {
            return null;
        }

        $signature = base64_decode(strtr($encodedSig, '-_', '+/'));

        // Try cached key first
        $cachedKey = $this->getCachedPublicKey();
        if ($cachedKey && $this->verifySignature($signature, $encodedPayload, $cachedKey)) {
            return $payload;
        }

        // Verification failed — key may have rotated. Fetch fresh.
        $freshKey = $this->fetchPublicKey();
        if ($freshKey === null) {
            return null;
        }

        if ($this->verifySignature($signature, $encodedPayload, $freshKey)) {
            return $payload;
        }

        return null;
    }

    private function verifySignature(string $signature, string $message, string $publicKey): bool
    {
        if ($signature === '' || $publicKey === '') {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($signature, $message, $publicKey);
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodePayload(string $encoded): ?array
    {
        $json = base64_decode(strtr($encoded, '-_', '+/'));

        $data = json_decode($json, true);
        if (! is_array($data) || ($data['exp'] ?? 0) < time()) {
            return null;
        }

        return $data;
    }

    private function getCachedPublicKey(): ?string
    {
        $hex = Cache::get(self::CACHE_KEY);
        if (! is_string($hex)) {
            return null;
        }

        $binary = hex2bin($hex);

        return $binary === false ? null : $binary;
    }

    private function fetchPublicKey(): ?string
    {
        try {
            $response = Http::timeout(5)
                ->get(rtrim($this->unbotableUrl, '/').'/api/public-key');

            if (! $response->ok()) {
                return null;
            }

            $hex = $response->json('public_key');

            if (! is_string($hex) || strlen($hex) !== 64) {
                return null;
            }

            Cache::put(self::CACHE_KEY, $hex, self::CACHE_TTL);

            $binary = hex2bin($hex);

            return $binary === false ? null : $binary;
        } catch (\Exception) {
            return null;
        }
    }
}
