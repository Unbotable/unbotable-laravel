<?php

namespace Unbotable\Laravel\Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Http;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Tests\TestCase;

class MiddlewareTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('/protected', fn () => 'ok')->middleware([StartSession::class, 'unbotable']);
        $router->post('/log-only', fn () => 'ok')->middleware([StartSession::class, 'unbotable:log_only']);
    }

    /** Service says allow. */
    private function fakeAllow(): void
    {
        Http::fake([
            '*/api/verdict' => Http::response(['allow' => true, 'verdict' => 'pass', 'score' => 0]),
            '*/api/public-key' => Http::response(['public_key' => $this->publicKeyHex]),
        ]);
    }

    /** Service says deny. */
    private function fakeDeny(): void
    {
        Http::fake([
            '*/api/verdict' => Http::response(['allow' => false, 'verdict' => 'block', 'score' => 100]),
            '*/api/public-key' => Http::response(['public_key' => $this->publicKeyHex]),
        ]);
    }

    /** Service is down. */
    private function fakeOutage(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
    }

    // ── the fast path ────────────────────────────────────────────────────

    /**
     * A clean signed pass with nothing new to report is allowed WITHOUT a
     * network call. This is not the middleware judging — it is honoring a
     * decision the service already signed. It keeps the common case off the
     * wire, which matters because this now sits on the submit path.
     */
    public function test_a_clean_pass_is_allowed_without_calling_the_service(): void
    {
        Http::fake();

        $this->post('/protected', ['_unbotable_token' => $this->mintToken()])
            ->assertOk()
            ->assertSee('ok');

        Http::assertNothingSent();
    }

    // ── evidence goes to the service, not to a local verdict ─────────────

    public function test_a_honeypot_trip_is_reported_and_the_service_decides(): void
    {
        $this->fakeDeny();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertStatus(302)->assertSessionHas('_unbotable_ok', true);

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/verdict')
            && $request['observed']['honeypot'] === true);
    }

    /**
     * The invariant, stated as a test: the package does not deny on its own.
     * Even with a honeypot trip in hand, if the service says allow, it allows.
     */
    public function test_the_service_can_overrule_local_evidence(): void
    {
        $this->fakeAllow();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertOk();
    }

    public function test_a_challenge_verdict_is_sent_for_a_decision(): void
    {
        $this->fakeAllow();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(['verdict' => 'challenge']),
            '_unbotable_challenge' => 'the-nonce',
        ])->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), '/api/verdict')
            && $request['challenge_response'] === 'the-nonce');
    }

    public function test_a_timing_violation_is_reported_as_evidence(): void
    {
        $this->fakeDeny();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_ts' => app(TimestampSigner::class)->issue(),
        ])->assertStatus(302);

        Http::assertSent(fn ($request) => $request['observed']['timing_ok'] === false);
    }

    /**
     * A form with no timestamp reports null — unjudgeable, not a violation.
     * Treating absent as failed would lock out every site that has not adopted
     * the floor yet.
     */
    public function test_absent_timing_is_reported_as_unjudgeable(): void
    {
        $this->fakeDeny();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertStatus(302);

        Http::assertSent(fn ($request) => $request['observed']['timing_ok'] === null);
    }

    public function test_replay_is_reported_after_the_limit(): void
    {
        $this->fakeDeny();
        $token = $this->mintToken();

        // Under the limit: fast path, nothing sent.
        for ($i = 0; $i < 3; $i++) {
            $this->post('/protected', ['_unbotable_token' => $token])->assertOk();
        }

        $this->post('/protected', ['_unbotable_token' => $token])->assertStatus(302);

        Http::assertSent(fn ($request) => $request['observed']['replayed'] === true);
    }

    // ── content ──────────────────────────────────────────────────────────

    public function test_content_signals_are_sent_when_enabled(): void
    {
        config(['unbotable.inspect_content' => true]);
        $this->fakeAllow();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            'message' => 'Have a look at https://spam.example/deal, it is a genuinely excellent offer today.',
        ])->assertOk();

        Http::assertSent(function ($request) {
            $content = $request['observed']['content'] ?? null;

            return $content !== null
                && $content['link_count'] === 1
                && in_array('spam.example', $content['link_domains'], true);
        });
    }

    /**
     * The promise, asserted rather than described: what leaves this server is
     * numbers. If the submitted text ever appears in the outbound request, this
     * fails.
     */
    public function test_the_submitted_text_never_leaves_the_server(): void
    {
        config(['unbotable.inspect_content' => true]);
        $this->fakeAllow();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            'message' => 'My account number is 8891 and I would like to discuss a private billing matter.',
        ])->assertOk();

        Http::assertSent(fn ($request) => ! str_contains($request->body(), 'account number')
            && ! str_contains($request->body(), '8891'));
    }

    public function test_content_is_not_inspected_unless_switched_on(): void
    {
        $this->fakeAllow();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            'message' => 'Have a look at https://spam.example/deal, it is a genuinely excellent offer today.',
        ])->assertOk();

        // No content to report and a clean pass token, so the fast path holds
        // and nothing is sent at all.
        Http::assertNothingSent();
    }

    // ── the bypass that used to exist ────────────────────────────────────

    /**
     * `_unbotable_status=unreachable` used to be a client-supplied field that
     * opened the gate: post it with no token and the request sailed through.
     * The field is gone; the server establishes reachability itself.
     */
    public function test_a_client_claiming_the_service_is_unreachable_no_longer_bypasses(): void
    {
        $this->fakeAllow(); // service is up, so the claim is a lie

        $this->postJson('/protected', ['_unbotable_status' => 'unreachable'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('_unbotable_token');
    }

    // ── missing token: outage vs no JavaScript ───────────────────────────

    public function test_a_missing_token_asks_for_javascript_when_the_service_is_up(): void
    {
        $this->fakeAllow();

        $response = $this->postJson('/protected', [])->assertStatus(422);

        $this->assertStringContainsString(
            'JavaScript is required',
            $response->json('errors._unbotable_token.0')
        );
    }

    /**
     * The same request during OUR outage must not tell the user to enable
     * JavaScript — their JavaScript was fine, we were down.
     */
    public function test_a_missing_token_falls_back_to_policy_when_the_service_is_down(): void
    {
        $this->fakeOutage();

        $this->post('/protected', [])->assertOk();
    }

    public function test_an_outage_still_honours_the_local_floor(): void
    {
        $this->fakeOutage();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertStatus(302);
    }

    public function test_an_outage_can_be_configured_to_close(): void
    {
        config(['unbotable.on_unreachable' => 'closed']);
        $this->fakeOutage();

        $this->post('/protected', ['_unbotable_token' => $this->mintToken(['verdict' => 'challenge'])])
            ->assertStatus(302);
    }

    // ── behaviors ───────────────────────────────────────────────────────

    /**
     * A denial the person can fix by trying again must SAY so. Faking success
     * at someone whose only mistake was submitting quickly convinces them the
     * site is broken — and they never learn to retry.
     */
    public function test_a_recoverable_denial_asks_the_user_to_try_again(): void
    {
        Http::fake([
            '*/api/verdict' => Http::response([
                'allow' => false, 'verdict' => 'block', 'score' => 70, 'recoverable' => true,
            ]),
            '*/api/public-key' => Http::response(['public_key' => $this->publicKeyHex]),
        ]);

        $response = $this->postJson('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_ts' => app(TimestampSigner::class)->issue(),
        ])->assertStatus(422);

        $this->assertStringContainsString('too quickly', (string) $response->json('message'));
    }

    /**
     * A honeypot or reputation denial is NOT recoverable and gets no
     * explanation — the only party who would learn anything from one is a bot.
     */
    public function test_an_unrecoverable_denial_stays_silent(): void
    {
        $this->fakeDeny();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertStatus(302)->assertSessionHas('_unbotable_ok', true);
    }

    public function test_abort_behaviour_returns_422(): void
    {
        config(['unbotable.on_block' => 'abort']);
        $this->fakeDeny();

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertStatus(422);
    }

    public function test_log_only_lets_a_denied_request_proceed(): void
    {
        $this->fakeDeny();

        $this->post('/log-only', [
            '_unbotable_token' => $this->mintToken(),
            '_unbotable_hp' => 'gotcha',
        ])->assertOk()->assertSee('ok');
    }

    public function test_log_only_also_covers_a_missing_token(): void
    {
        $this->fakeAllow();

        $this->post('/log-only', [])->assertOk();
    }
}
