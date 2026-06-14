<?php

namespace Unbotable\Laravel\Tests\Unit;

use Unbotable\Laravel\Blade\UnbotableDirectives;
use Unbotable\Laravel\Services\TimestampSigner;
use Unbotable\Laravel\Tests\TestCase;

class DirectivesTest extends TestCase
{
    public function test_js_directive_emits_the_script_and_url(): void
    {
        $html = UnbotableDirectives::unbotableJs();

        $this->assertStringContainsString('https://unbotable.test/unbotable.js', $html);
        $this->assertStringContainsString("window.UNBOTABLE_URL = 'https://unbotable.test/api/assess'", $html);
        $this->assertStringNotContainsStringIgnoringCase('shield', $html);
    }

    public function test_honeypot_renders_the_trap_field(): void
    {
        $this->assertStringContainsString('name="_unbotable_hp"', UnbotableDirectives::unbotableHoneypot());
    }

    public function test_timestamp_directive_produces_a_verifiable_field(): void
    {
        $html = UnbotableDirectives::unbotableTimestamp();
        $this->assertStringContainsString('name="_unbotable_ts"', $html);

        preg_match('/value="([^"]+)"/', $html, $m);
        $value = htmlspecialchars_decode($m[1], ENT_QUOTES);

        $this->assertNotNull(app(TimestampSigner::class)->elapsedSeconds($value));
    }

    public function test_wire_directive_references_the_global(): void
    {
        $html = UnbotableDirectives::unbotableWire('#contact-form');

        $this->assertStringContainsString('Unbotable.wire', $html);
        $this->assertStringContainsString('#contact-form', $html);
    }
}
