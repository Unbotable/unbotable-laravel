<?php

namespace Unbotable\Laravel\Services;

/**
 * Verifies a proof-of-work solution locally. The challenge lives inside the
 * signed token (so it can't be tampered with), and the solution is just a
 * hash preimage check — no secret and no network call needed.
 */
class PowVerifier
{
    /**
     * @param  array{nonce?: string, difficulty?: int, algorithm?: string}  $challenge
     */
    public function verify(array $challenge, ?string $solution): bool
    {
        if ($solution === null || $solution === '') {
            return false;
        }

        if (! isset($challenge['nonce'], $challenge['difficulty'], $challenge['algorithm'])) {
            return false;
        }

        $algorithm = (string) $challenge['algorithm'];
        if (! in_array($algorithm, hash_algos(), true)) {
            return false;
        }

        $hash = hash($algorithm, $challenge['nonce'].$solution);
        $requiredPrefix = str_repeat('0', ((int) $challenge['difficulty']) * 2);

        return str_starts_with($hash, $requiredPrefix);
    }
}
