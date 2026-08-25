<?php

namespace Unbotable\Laravel\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class TokenValidator
{
    private const CACHE_KEY = 'unbotable.public_key';

    private const CACHE_TTL = 3600; // 1 hour

    /**
     * How long to stop re-fetching after a fetch failed to help.
     *
     * A signature that will not verify is treated as possible key rotation, so
     * the fresh key is fetched. But the overwhelmingly common cause is simply a
     * forged or corrupt token — and a bot only needs a payload that base64
     * decodes to JSON with a future `exp` to trigger it. Without this cooldown
     * every junk submission costs one outbound HTTP request, which turns a
     * spammed site into a client hammering the Unbotable service on the
     * spammer's behalf.
     *
     * Kept short so a genuine key rotation still self-heals within a minute.
     */
    private const REFETCH_COOLDOWN_KEY = 'unbotable.public_key.refetch_cooldown';

    private const REFETCH_COOLDOWN = 60;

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

        // Verification failed against the cached key. That is either a rotated
        // key (rare, worth a fetch) or a forged token (common, worth nothing).
        // We cannot tell them apart, so we fetch — but at most once per
        // cooldown, so a flood of junk tokens cannot be amplified into a flood
        // of outbound requests.
        if (Cache::get(self::REFETCH_COOLDOWN_KEY)) {
            return null;
        }

        $freshKey = $this->fetchPublicKey();
        if ($freshKey === null) {
            return null;
        }

        if ($this->verifySignature($signature, $encodedPayload, $freshKey)) {
            return $payload;
        }

        // The fresh key did not help either, so this token is simply bad.
        // Stop fetching for a while.
        Cache::put(self::REFETCH_COOLDOWN_KEY, true, self::REFETCH_COOLDOWN);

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
