<?php

namespace Unbotable\Laravel\Services;

/**
 * Signs a render-time marker dropped into protected forms (@unbotableTimestamp).
 *
 * This is the JS-free, Unbotable-independent floor: the form records *when it was
 * rendered*, signed with the app's own key, and the middleware rejects any
 * submission that arrives faster than a human could fill it. No browser JS and
 * no call to the central Unbotable service are involved, so it keeps working even
 * when Unbotable is unreachable.
 */
class TimestampSigner
{
    public function __construct(private readonly string $key) {}

    /**
     * Issue a signed "rendered at now" token: "{unix_ts}.{hmac}".
     */
    public function issue(): string
    {
        $ts = (string) time();
        $sig = $this->sign($ts);

        return $ts.'.'.$sig;
    }

    /**
     * Seconds elapsed since the form was rendered, or null if the field is
     * missing or its signature doesn't verify (forged / tampered).
     */
    public function elapsedSeconds(?string $field): ?int
    {
        if (! is_string($field) || ! str_contains($field, '.')) {
            return null;
        }

        [$ts, $sig] = explode('.', $field, 2);

        if (! ctype_digit($ts) || ! hash_equals($this->sign($ts), $sig)) {
            return null;
        }

        return time() - (int) $ts;
    }

    private function sign(string $ts): string
    {
        return hash_hmac('sha256', $ts, $this->key);
    }
}
