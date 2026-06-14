<?php

namespace Unbotable\Laravel\Tests\Feature;

use Illuminate\Session\Middleware\StartSession;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Tests\TestCase;

class MiddlewareTest extends TestCase
{
    protected function defineRoutes($router): void
    {
        $router->post('/protected', fn () => 'ok')
            ->middleware([StartSession::class, 'unbotable']);

        $router->post('/log-only', fn () => 'ok')
            ->middleware([StartSession::class, 'unbotable:log_only']);
    }

    public function test_pass_verdict_is_allowed_through(): void
    {
        $this->post('/protected', ['_unbotable_token' => $this->mintToken(['verdict' => 'pass'])])
            ->assertOk()
            ->assertSee('ok');
    }

    public function test_block_verdict_is_blocked_with_fake_success(): void
    {
        $this->post('/protected', ['_unbotable_token' => $this->mintToken(['verdict' => 'block'])])
            ->assertStatus(302)
            ->assertSessionHas('_unbotable_ok', true);
    }

    public function test_block_verdict_can_abort_when_configured(): void
    {
        config(['unbotable.on_block' => 'abort']);

        $this->post('/protected', ['_unbotable_token' => $this->mintToken(['verdict' => 'block'])])
            ->assertStatus(422);
    }

    public function test_challenge_is_blocked_without_a_pow_solution(): void
    {
        $token = $this->mintToken([
            'verdict' => 'challenge',
            'pow' => ['nonce' => 'test-nonce', 'difficulty' => 1, 'algorithm' => 'sha256'],
        ]);

        $this->post('/protected', ['_unbotable_token' => $token])->assertStatus(302);
    }

    public function test_challenge_passes_with_a_valid_pow_solution(): void
    {
        $token = $this->mintToken([
            'verdict' => 'challenge',
            'pow' => ['nonce' => 'test-nonce', 'difficulty' => 1, 'algorithm' => 'sha256'],
        ]);

        $this->post('/protected', [
            '_unbotable_token' => $token,
            '_unbotable_pow' => $this->solvePow('test-nonce', 1),
        ])->assertOk()->assertSee('ok');
    }

    public function test_honeypot_blocks_even_a_pass_token(): void
    {
        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(['verdict' => 'pass']),
            '_unbotable_hp' => 'gotcha',
        ])->assertStatus(302);
    }

    public function test_too_fast_submission_is_blocked(): void
    {
        $freshTimestamp = app(TimestampSigner::class)->issue(); // elapsed ~0s < 2s floor

        $this->post('/protected', [
            '_unbotable_token' => $this->mintToken(['verdict' => 'pass']),
            '_unbotable_ts' => $freshTimestamp,
        ])->assertStatus(302);
    }

    public function test_unreachable_passes_when_policy_is_open(): void
    {
        $this->post('/protected', ['_unbotable_status' => 'unreachable'])
            ->assertOk()
            ->assertSee('ok');
    }

    public function test_unreachable_is_blocked_when_policy_is_closed(): void
    {
        config(['unbotable.on_unreachable' => 'closed']);

        $this->post('/protected', ['_unbotable_status' => 'unreachable'])
            ->assertStatus(302);
    }

    public function test_token_replay_is_throttled(): void
    {
        $token = $this->mintToken(['verdict' => 'pass']);

        // replay_max_uses defaults to 3 → the 4th use is rejected.
        for ($i = 1; $i <= 3; $i++) {
            $this->post('/protected', ['_unbotable_token' => $token])->assertOk();
        }

        $this->post('/protected', ['_unbotable_token' => $token])->assertStatus(302);
    }

    public function test_log_only_lets_a_blocked_request_proceed(): void
    {
        $this->post('/log-only', ['_unbotable_token' => $this->mintToken(['verdict' => 'block'])])
            ->assertOk()
            ->assertSee('ok');
    }

    public function test_missing_token_is_blocked(): void
    {
        $this->post('/protected', [])->assertStatus(302);
    }
}
