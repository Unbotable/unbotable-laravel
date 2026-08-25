<?php

namespace Unbotable\Laravel\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Unbotable\Laravel\Services\ContentExtractor;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Services\TokenValidator;
use Unbotable\Laravel\Services\VerdictClient;

/**
 * Gathers evidence. Does not judge it.
 *
 * ── The invariant ────────────────────────────────────────────────────────
 *
 * This middleware may ALLOW a request on the service's signed say-so. It may
 * never DENY one on its own — except during an outage it detected first-hand.
 *
 * That rule exists because of a timing problem. /api/assess runs while the form
 * is still being filled in, so the token it signs cannot know about the
 * honeypot or the timing floor: neither exists until submit. The old design
 * closed that gap by having this class reach its own verdict, combining the
 * token with its own checks. Three things went wrong as a result:
 *
 *   1. The service never learned about the strongest evidence anyone had. A
 *      honeypot trip on one site taught the fleet nothing.
 *   2. Two independent decision points encoded policy, neither with the whole
 *      picture, and they could disagree.
 *   3. To know whether the service was reachable, this class trusted a form
 *      field the BROWSER sent. Posting `_unbotable_status=unreachable` with no
 *      token walked straight past everything. That field no longer exists.
 *
 * Now: observe, report, obey. The service holds both halves.
 */
class ValidateUnbotableToken
{
    public function __construct(
        private readonly TokenValidator $validator,
        private readonly TimestampSigner $timestamp,
        private readonly VerdictClient $client,
        private readonly ContentExtractor $content,
    ) {}

    public function handle(Request $request, Closure $next, ?string $behavior = null): Response
    {
        $behavior ??= config('unbotable.on_block', 'fake_success');

        $token = $request->input(config('unbotable.token_field', '_unbotable_token'));
        $payload = is_string($token) && $token !== '' ? $this->validator->verify($token) : null;

        // No usable token. Usually one of two things, and they want different
        // answers: a bot posting straight at the endpoint, or a real person with
        // JavaScript off. Handled separately from a denial so the second case
        // gets told what is wrong instead of a silent fake success.
        if ($payload === null) {
            return $this->handleMissingToken($request, $next, $behavior);
        }

        // ── Evidence. Observed here, judged by the service. ──────────────────
        $observed = [
            'honeypot' => filled($request->input(config('unbotable.honeypot_field', '_unbotable_hp'))),
            'timing_ok' => $this->timingOk($request),
            'replayed' => $this->isReplayed($payload),
            // Derived locally; the text itself never leaves this server.
            'content' => config('unbotable.inspect_content')
                ? $this->content->extract($request)
                : null,
        ];

        $request->attributes->set('unbotable_verdict', $payload['verdict'] ?? null);
        $request->attributes->set('unbotable_score', $payload['score'] ?? null);
        $request->attributes->set('unbotable_hash', $payload['hash'] ?? null);

        // Fast path: the service already said pass, and nothing happened since
        // that it would want to know about. Allowing here is not an independent
        // judgment — it is honoring a decision the service already signed. It
        // keeps the common case free of a network round-trip on the submit path.
        if ($this->nothingToReport($payload, $observed)) {
            return $next($request);
        }

        $decision = $this->client->decide(
            $token,
            $observed,
            $request->input(config('unbotable.challenge_field', '_unbotable_challenge'))
        );

        // We could not get an answer. Note "we" — established by our own failed
        // request, not claimed by the client.
        if ($decision === null) {
            return $this->handleOutage($request, $next, $behavior, $observed);
        }

        if ($decision['allow']) {
            return $next($request);
        }

        // A self-healing denial deserves an explanation. Faking success at
        // someone whose only mistake was submitting quickly leaves them
        // convinced the site is broken — the same silence this package just
        // removed from the no-JS path.
        if ($decision['recoverable'] && $behavior !== 'log_only') {
            return $this->retryable($request);
        }

        return $this->deny($request, $next, $behavior, [
            'verdict' => $decision['verdict'],
            'score' => $decision['score'],
            'observed' => $observed,
        ]);
    }

    /**
     * True when the service's signed verdict is already `pass` and we have
     * nothing new to add. Any evidence at all — or any verdict other than pass
     * — means the service must be asked.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $observed
     */
    private function nothingToReport(array $payload, array $observed): bool
    {
        if (($payload['verdict'] ?? null) !== 'pass') {
            return false;
        }

        // Content is never "nothing to report": a clean-looking client posting
        // a link-laden message is exactly the case the fast path must not skip.
        if (! empty($observed['content'])) {
            return false;
        }

        return ! $observed['honeypot']
            && ! $observed['replayed']
            && $observed['timing_ok'] !== false;
    }

    /**
     * Tri-state on purpose.
     *   true  — a valid signed timestamp, and enough time elapsed
     *   false — a valid signed timestamp, submitted too fast
     *   null  — no timestamp wired on this form, or the signature did not
     *           verify. UNJUDGEABLE, not a violation: a site that has not
     *           adopted @unbotableTimestamp yet must not be treated as hostile.
     */
    private function timingOk(Request $request): ?bool
    {
        $elapsed = $this->timestamp->elapsedSeconds(
            $request->input(config('unbotable.timestamp_field', '_unbotable_ts'))
        );

        if ($elapsed === null) {
            return null;
        }

        return $elapsed >= (int) config('unbotable.min_submit_seconds', 2);
    }

    /**
     * Replay-throttle: count this token's uses and report whether it has passed
     * the allowed number. Counted in this app's own cache so it keeps working
     * during an outage, and expires with the token so it self-cleans.
     *
     * Reported as evidence, never acted on here.
     *
     * @param  array<string, mixed>  $payload
     */
    private function isReplayed(array $payload): bool
    {
        $jti = $payload['jti'] ?? null;
        if (! $jti) {
            return false;
        }

        $key = 'unbotable:replay:'.$jti;
        $ttl = max(1, (int) ($payload['exp'] ?? time()) - time());

        Cache::add($key, 0, $ttl);
        $uses = (int) Cache::increment($key);

        return $uses > (int) config('unbotable.replay_max_uses', 3);
    }

    /**
     * The service is unreachable, so the local floor is all we have. It applies
     * ONLY here — during an outage — rather than running as a parallel policy
     * alongside the service.
     *
     * @param  array<string, mixed>  $observed
     */
    private function handleOutage(Request $request, Closure $next, string $behavior, array $observed): Response
    {
        $localFloorTripped = $observed['honeypot'] || $observed['timing_ok'] === false;

        if ($localFloorTripped) {
            return $this->deny($request, $next, $behavior, ['reason' => 'local_floor', 'observed' => $observed]);
        }

        if (config('unbotable.on_unreachable', 'open') === 'open') {
            Log::info('Unbotable unreachable — allowing on policy', ['url' => $request->url()]);

            return $next($request);
        }

        return $this->deny($request, $next, $behavior, ['reason' => 'unreachable_closed']);
    }

    private function handleMissingToken(Request $request, Closure $next, string $behavior): Response
    {
        $policy = config('unbotable.on_missing_token', 'require_js');

        Log::info('Unbotable: submission with no token', [
            'url' => $request->url(),
            'ip' => $request->ip(),
        ]);

        // `log_only` is an observe-only mode for the WHOLE middleware, not just
        // for denials — if the operator has said "watch, don't act", that has to
        // include this path. Both consuming sites run their entire auth test
        // suite this way, posting without tokens; throwing a validation error at
        // them here would break every one of those tests and, worse, would do it
        // in exactly the mode chosen to guarantee nothing breaks.
        if ($behavior === 'log_only' || $policy === 'log_only') {
            return $next($request);
        }

        // A missing token has two very different causes that produce an
        // identical request: the service was down when the browser tried to get
        // one, or the visitor has JavaScript off. Telling someone to enable
        // JavaScript during OUR outage would be both wrong and insulting, so we
        // check which it is — by asking the service, not by believing a field
        // the browser sent.
        if (! $this->client->isReachable()) {
            return $this->handleOutage($request, $next, $behavior, [
                'honeypot' => filled($request->input(config('unbotable.honeypot_field', '_unbotable_hp'))),
                'timing_ok' => $this->timingOk($request),
                'replayed' => false,
            ]);
        }

        if ($policy === 'require_js') {
            $message = (string) config(
                'unbotable.missing_token_message',
                'JavaScript is required to submit this form. Please enable it and try again.'
            );

            // Scaffolds only render the error keys they know about — a stock
            // Breeze login renders `email` and `password` and nothing else — so
            // an error keyed on our own field name is invisible by default.
            // `missing_token_error_field` lets a site point it at one it shows.
            $field = config('unbotable.missing_token_error_field')
                ?? config('unbotable.token_field', '_unbotable_token');

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'errors' => [$field => [$message]],
                ], 422);
            }

            // RETURNED, not thrown. Throwing a ValidationException from
            // middleware skips StartSession's save-on-return, so the flashed
            // errors never reach the redirected-to request and the user gets
            // bounced back to a silent, untouched form — the exact failure this
            // policy exists to prevent. Returning the redirect sends it back
            // through the middleware stack normally, so the session is written.
            $redirect = back()
                ->withInput($request->except(['password', 'password_confirmation']))
                ->withErrors([$field => $message]);

            // Only fall back to the `status` flash when the site has NOT told
            // us which field it renders. If it has, the error is already
            // visible and flashing as well shows the same sentence twice.
            if (config('unbotable.missing_token_error_field') === null) {
                $redirect->with('status', $message);
            }

            return $redirect;
        }

        return $this->deny($request, $next, $behavior, ['reason' => 'no_token']);
    }

    /**
     * Denied for a reason that fixes itself on the next attempt.
     *
     * Submitted faster than the timing floor, or a token reused once too often.
     * Both have innocent causes and both clear themselves: the form re-renders
     * with a fresh timestamp and the same person sails straight through. So
     * they are told, not fooled — a fake success here only convinces a real
     * user the site is broken.
     */
    private function retryable(Request $request): Response
    {
        Log::info('Unbotable denied a recoverable submission', ['url' => $request->url()]);

        $message = (string) config(
            'unbotable.retry_message',
            'That was submitted a little too quickly. Please try again.'
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 422);
        }

        $field = config('unbotable.missing_token_error_field')
            ?? config('unbotable.token_field', '_unbotable_token');

        $redirect = back()
            ->withInput($request->except(['password', 'password_confirmation']))
            ->withErrors([$field => $message]);

        if (config('unbotable.missing_token_error_field') === null) {
            $redirect->with('status', $message);
        }

        return $redirect;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function deny(Request $request, Closure $next, string $behavior, array $context): Response
    {
        Log::info('Unbotable denied request', array_merge([
            'url' => $request->url(),
            'ip' => $request->ip(),
        ], $context));

        // Observe-only: log what would have happened and let it through.
        if ($behavior === 'log_only') {
            return $next($request);
        }

        if ($behavior === 'abort') {
            abort(422);
        }

        return $this->fakeSuccess($request);
    }

    private function fakeSuccess(Request $request): Response
    {
        $redirect = config('unbotable.fake_success_redirect')
            ? redirect(config('unbotable.fake_success_redirect'))
            : redirect()->back();

        return $redirect->with(config('unbotable.fake_success_key', '_unbotable_ok'), true);
    }
}
