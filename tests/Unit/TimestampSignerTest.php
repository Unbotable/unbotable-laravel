<?php

namespace Unbotable\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Unbotable\Laravel\Services\TimestampSigner;

class TimestampSignerTest extends TestCase
{
    private TimestampSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signer = new TimestampSigner('a-test-signing-key-at-least-32-chars');
    }

    public function test_issue_then_elapsed_round_trips(): void
    {
        $elapsed = $this->signer->elapsedSeconds($this->signer->issue());

        $this->assertNotNull($elapsed);
        $this->assertGreaterThanOrEqual(0, $elapsed);
        $this->assertLessThan(5, $elapsed);
    }

    public function test_rejects_a_tampered_signature(): void
    {
        [$ts, $sig] = explode('.', $this->signer->issue(), 2);

        $this->assertNull($this->signer->elapsedSeconds($ts.'.'.strrev($sig)));
    }

    public function test_rejects_a_forged_timestamp(): void
    {
        // Keep a valid signature but rewind the timestamp it was issued for.
        [$ts, $sig] = explode('.', $this->signer->issue(), 2);

        $this->assertNull($this->signer->elapsedSeconds(((int) $ts - 100).'.'.$sig));
    }

    public function test_null_or_malformed_field_returns_null(): void
    {
        $this->assertNull($this->signer->elapsedSeconds(null));
        $this->assertNull($this->signer->elapsedSeconds('no-separator'));
        $this->assertNull($this->signer->elapsedSeconds('not-numeric.deadbeef'));
    }
}
