<?php

namespace Unbotable\Laravel\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Unbotable\Laravel\Services\PowVerifier;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Services\TokenValidator;

class ValidateUnbotableToken
{
    public function __construct(
        private readonly TokenValidator $validator,
        private readonly PowVerifier $pow,
        private readonly TimestampSigner $timestamp,
    ) {}

    public function handle(Request $request, Closure $next, ?string $behavior = null): Response
    {
        $behavior ??= config('unbotable.on_block', 'fake_success');

        // ── Local floor (no JS, no Unbotable service) ───────────────────────────

        // Honeypot — unspoofable; filled means bot regardless of anything else.
        $honeypotTripped = filled($request->input(config('unbotable.honeypot_field', '_unbotable_hp')));

        // Signed render-timestamp — too-fast submission is a bot.
        $tooFast = false;
        $elapsed = $this->timestamp->elapsedSeconds($request->input(config('unbotable.timestamp_field', '_unbotable_ts')));
        if ($elapsed !== null && $elapsed < (int) config('unbotable.min_submit_seconds', 2)) {
            $tooFast = true;
        }

        // ── Central layer (Unbotable token) ─────────────────────────────────────

        $unreachable = $request->input(config('unbotable.status_field', '_unbotable_status')) === 'unreachable';
        $token = $request->input('_unbotable_token');
        $payload = $token ? $this->validator->verify($token) : null;
        $verdict = $payload['verdict'] ?? ($unreachable ? 'unreachable' : 'block');

        // Replay-throttle (B6): a single token may only be used a few times.
        // Tracked in this app's own cache, keyed by jti, so it survives a Unbotable
        // outage and never calls back to the service.
        $replayed = $payload !== null && $this->isReplayed($payload);

        $request->attributes->set('unbotable_verdict', $verdict);
        $request->attributes->set('unbotable_score', $payload['score'] ?? null);
        $request->attributes->set('unbotable_hash', $payload['hash'] ?? null);

        $allowed = ! $honeypotTripped
            && ! $tooFast
            && ! $replayed
            && $this->passes($verdict, $payload, $request);

        if ($allowed) {
            return $next($request);
        }

        Log::info('Unbotable blocked request', [
            'url' => $request->url(),
            'verdict' => $verdict,
            'score' => $payload['score'] ?? 'no_token',
            'honeypot' => $honeypotTripped,
            'too_fast' => $tooFast,
            'replayed' => $replayed,
            'unreachable' => $unreachable,
            'hash' => $payload['hash'] ?? null,
            'ip' => $request->ip(),
        ]);

        // Observe-only mode: log the block but let the request proceed.
        if ($behavior === 'log_only') {
            return $next($request);
        }

        return $this->handleBlock($request, $behavior);
    }

    /**
     * Replay-throttle: increment this token's per-jti use counter and report
     * whether it has now exceeded the allowed number of uses. The counter
     * expires when the token would (from its `exp` claim), so it self-cleans.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isReplayed(array $payload): bool
    {
        $jti = $payload['jti'] ?? null;
        if (! $jti) {
            return false; // older token without a jti — nothing to throttle
        }

        $key = 'unbotable:replay:'.$jti;
        $ttl = max(1, (int) ($payload['exp'] ?? time()) - time());

        // Seed the counter at 0 on first sight with the token's remaining life,
        // then count this use.
        Cache::add($key, 0, $ttl);
        $uses = (int) Cache::increment($key);

        return $uses > (int) config('unbotable.replay_max_uses', 3);
    }

    /**
     * Decide whether the Unbotable verdict allows the request. The local floor
     * (honeypot / too-fast) is evaluated separately by the caller and can still
     * veto a "pass".
     *
     * @param  array<string, mixed>|null  $payload
     */
    private function passes(string $verdict, ?array $payload, Request $request): bool
    {
        if ($verdict === 'pass') {
            return true;
        }

        if ($verdict === 'challenge') {
            $challenge = $payload['pow'] ?? null;

            return is_array($challenge)
                && $this->pow->verify($challenge, $request->input('_unbotable_pow'));
        }

        // Unbotable was unreachable (outage). Fall back to policy — the local floor
        // already ran, so "open" still isn't naked.
        if ($verdict === 'unreachable') {
            return config('unbotable.on_unreachable', 'open') === 'open';
        }

        return false; // block, or no/invalid token
    }

    private function handleBlock(Request $request, string $behavior): Response
    {
        return match ($behavior) {
            'abort' => abort(422),
            default => $this->fakeSuccess($request),
        };
    }

    private function fakeSuccess(Request $request): Response
    {
        $redirect = config('unbotable.fake_success_redirect')
            ? redirect(config('unbotable.fake_success_redirect'))
            : redirect()->back();

        return $redirect->with(config('unbotable.fake_success_key'), true);
    }
}
