<?php

namespace Unbotable\Laravel\Tests\Unit;

use Illuminate\Support\Facades\Blade;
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

    /**
     * The regression gate for the bug that silently disarmed the timing floor
     * in production for months.
     *
     * A Blade directive callback returns a string spliced into the CACHED
     * compiled view. The old registration returned literal HTML, so
     *
     * @unbotableTimestamp baked one time() value into the compiled file — and
     * behind `view:cache` that meant the value was frozen at DEPLOY time. Every
     * submission was measured against the last deploy, so nothing was ever "too
     * fast" and the floor never fired once.
     *
     * The existing tests in this file all call the static methods directly, so
     * none of them could see it. This one inspects what actually gets compiled.
     */
    public function test_directives_compile_to_render_time_code_not_baked_output(): void
    {
        foreach (['@unbotableTimestamp', '@unbotableTimestampMeta', '@unbotableJs', '@unbotableHoneypot'] as $directive) {
            $compiled = Blade::compileString($directive);

            $this->assertStringContainsString(
                '<?php echo',
                $compiled,
                "{$directive} must compile to code evaluated per render."
            );
        }
    }

    /**
     * The consequence, stated directly: a compiled timestamp directive must not
     * carry a value. If it does, every visitor shares one timestamp.
     */
    public function test_the_compiled_timestamp_carries_no_baked_value(): void
    {
        $compiled = Blade::compileString('@unbotableTimestamp');

        $this->assertStringNotContainsString('value="', $compiled);
        $this->assertStringNotContainsString('name="_unbotable_ts"', $compiled);
    }

    public function test_the_timestamp_meta_tag_is_verifiable(): void
    {
        $html = UnbotableDirectives::unbotableTimestampMeta();

        $this->assertStringContainsString('name="unbotable-ts"', $html);

        preg_match('/content="([^"]+)"/', $html, $m);
        $value = htmlspecialchars_decode($m[1], ENT_QUOTES);

        $this->assertNotNull(app(TimestampSigner::class)->elapsedSeconds($value));
    }

    public function test_the_honeypot_field_name_follows_config(): void
    {
        config(['unbotable.honeypot_field' => '_custom_trap']);

        $this->assertStringContainsString('name="_custom_trap"', UnbotableDirectives::unbotableHoneypot());
        $this->assertStringContainsString('[name="_custom_trap"]', UnbotableDirectives::unbotableWire('#f'));
    }

    public function test_the_js_directive_publishes_the_site_id(): void
    {
        config(['unbotable.site_id' => 'my-site']);

        $this->assertStringContainsString('window.UNBOTABLE_SITE = "my-site"', UnbotableDirectives::unbotableJs());
    }
}
