<?php

namespace Unbotable\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Unbotable\Laravel\Services\PowVerifier;

class PowVerifierTest extends TestCase
{
    private PowVerifier $pow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pow = new PowVerifier;
    }

    private function solve(string $nonce, int $difficulty, string $algo = 'sha256'): string
    {
        $prefix = str_repeat('0', $difficulty * 2);
        for ($i = 0; ; $i++) {
            if (str_starts_with(hash($algo, $nonce.$i), $prefix)) {
                return (string) $i;
            }
        }
    }

    public function test_accepts_a_valid_solution(): void
    {
        $challenge = ['nonce' => 'abc123', 'difficulty' => 1, 'algorithm' => 'sha256'];

        $this->assertTrue($this->pow->verify($challenge, $this->solve('abc123', 1)));
    }

    public function test_rejects_a_wrong_solution(): void
    {
        $challenge = ['nonce' => 'abc', 'difficulty' => 2, 'algorithm' => 'sha256'];

        $this->assertFalse($this->pow->verify($challenge, 'definitely-not-it'));
    }

    public function test_rejects_null_and_empty_solutions(): void
    {
        $challenge = ['nonce' => 'abc', 'difficulty' => 1, 'algorithm' => 'sha256'];

        $this->assertFalse($this->pow->verify($challenge, null));
        $this->assertFalse($this->pow->verify($challenge, ''));
    }

    public function test_rejects_missing_challenge_fields(): void
    {
        $this->assertFalse($this->pow->verify(['nonce' => 'a'], 'x'));
        $this->assertFalse($this->pow->verify(['difficulty' => 1, 'algorithm' => 'sha256'], 'x'));
    }

    public function test_rejects_unknown_algorithm(): void
    {
        $challenge = ['nonce' => 'a', 'difficulty' => 1, 'algorithm' => 'not-a-real-hash'];

        $this->assertFalse($this->pow->verify($challenge, 'x'));
    }
}
