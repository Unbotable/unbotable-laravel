<?php

namespace Unbotable\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Unbotable\Laravel\Services\TokenValidator;
use Unbotable\Laravel\Tests\TestCase;

class TokenValidatorTest extends TestCase
{
    private function validator(): TokenValidator
    {
        return new TokenValidator('https://unbotable.test');
    }

    public function test_verifies_a_valid_token_with_the_cached_key(): void
    {
        // The base TestCase already primed the correct cached public key.
        $payload = $this->validator()->verify($this->mintToken(['verdict' => 'pass']));

        $this->assertIsArray($payload);
        $this->assertSame('pass', $payload['verdict']);
    }

    public function test_fetches_a_fresh_key_when_the_cached_one_fails(): void
    {
        // Cached key is wrong → validator must refetch and succeed (key rotation).
        Cache::put('unbotable.public_key', str_repeat('0', 64), 3600);
        Http::fake(['*/api/public-key' => Http::response(['public_key' => $this->publicKeyHex])]);

        $this->assertIsArray($this->validator()->verify($this->mintToken()));
        Http::assertSentCount(1);
    }

    public function test_expired_token_is_rejected(): void
    {
        $this->assertNull($this->validator()->verify($this->mintToken(['exp' => time() - 10])));
    }

    public function test_malformed_token_is_rejected(): void
    {
        $this->assertNull($this->validator()->verify('not-a-token'));
        $this->assertNull($this->validator()->verify('garbage.payload'));
    }

    public function test_service_returning_a_bad_key_yields_null(): void
    {
        Cache::put('unbotable.public_key', str_repeat('0', 64), 3600);
        Http::fake(['*/api/public-key' => Http::response(['public_key' => 'too-short'])]);

        $this->assertNull($this->validator()->verify($this->mintToken()));
    }
}
