<?php

namespace Unbotable\Laravel\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Asks the Unbotable service to decide a submission.
 *
 * This is the whole reason the package no longer reaches its own verdict. The
 * token is signed before the form is submitted, so it cannot possibly account
 * for the honeypot or the timing floor. We observe those, report them, and the
 * service — which also holds the identity's history across every other site —
 * makes the call.
 *
 * Reporting rather than judging has a second benefit: evidence this site
 * gathers lands on the identity's record, so the next site the same device
 * visits already knows about it.
 */
class VerdictClient
{
    private const HEALTH_KEY = 'unbotable:reachable';

    private const HEALTH_TTL = 30;

    public function __construct(private readonly string $unbotableUrl) {}

    /**
     * Is the service reachable right now?
     *
     * Needed to tell two very different situations apart when a submission
     * arrives with no token: the service was down when the browser tried to get
     * one, or the visitor has JavaScript disabled. Both produce an identical
     * request, and they deserve opposite responses — allow-on-policy versus
     * "please enable JavaScript".
     *
     * We answer it by asking the service ourselves rather than by believing a
     * form field, which is the entire point of the redesign. Cached briefly so
     * a flood of tokenless posts cannot turn this into an outbound flood.
     */
    public function isReachable(): bool
    {
        return (bool) Cache::remember(self::HEALTH_KEY, self::HEALTH_TTL, function () {
            try {
                return Http::timeout((int) config('unbotable.verdict_timeout', 3))
                    ->get(rtrim($this->unbotableUrl, '/').'/api/public-key')
                    ->successful();
            } catch (\Throwable) {
                return false;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $observed
     * @return array{allow: bool, verdict: string|null, score: int|null, recoverable: bool}|null null when
     *                                                                                           the service could not be reached — the caller applies its outage
     *                                                                                           policy, having established unreachability first-hand rather than
     *                                                                                           being told so by the client.
     */
    public function decide(string $token, array $observed, ?string $challengeResponse = null): ?array
    {
        try {
            $response = Http::timeout((int) config('unbotable.verdict_timeout', 3))
                ->acceptJson()
                ->post(rtrim($this->unbotableUrl, '/').'/api/verdict', array_filter([
                    'token' => $token,
                    'site' => config('unbotable.site_id'),
                    'challenge_response' => $challengeResponse,
                    'observed' => $observed,
                ], static fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            Log::warning('Unbotable unreachable', ['error' => $e->getMessage()]);

            return null;
        }

        // A 422 is a decision (an unverifiable token), not an outage — the
        // service answered. Only a transport failure or a server error means we
        // genuinely could not get an answer.
        if ($response->serverError()) {
            Log::warning('Unbotable returned a server error', ['status' => $response->status()]);

            return null;
        }

        $body = $response->json();

        if (! is_array($body) || ! array_key_exists('allow', $body)) {
            Log::warning('Unbotable returned an unrecognised response');

            return null;
        }

        return [
            'allow' => (bool) $body['allow'],
            'verdict' => $body['verdict'] ?? null,
            'score' => $body['score'] ?? null,
            // Whether a denial is worth explaining to the person. Defaults
            // false so an older service that does not send it degrades to the
            // previous silent behavior rather than erroring.
            'recoverable' => (bool) ($body['recoverable'] ?? false),
        ];
    }
}
