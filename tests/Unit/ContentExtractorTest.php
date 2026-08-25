<?php

namespace Unbotable\Laravel\Tests\Unit;

use Illuminate\Http\Request;
use Unbotable\Laravel\Services\ContentExtractor;
use Unbotable\Laravel\Tests\TestCase;

/**
 * The extractor is where the privacy promise actually lives: it is the last
 * point at which the submitted text exists, and everything downstream sees only
 * numbers. Most of these tests exist to prove the text does not escape.
 */
class ContentExtractorTest extends TestCase
{
    private function extract(array $input): ?array
    {
        return (new ContentExtractor)->extract(Request::create('/submit', 'POST', $input));
    }

    /** A login has nothing to judge, and must not pretend otherwise. */
    public function test_a_form_without_prose_yields_nothing(): void
    {
        $this->assertNull($this->extract([
            'email' => 'someone@example.com',
            'password' => 'hunter2hunter2',
        ]));
    }

    public function test_credentials_are_never_inspected(): void
    {
        // Long enough to be mistaken for prose if the exclusion list failed.
        $secret = str_repeat('this-is-a-passphrase-not-a-message ', 4);

        foreach (['password', 'current_password', '_token', 'api_key', 'otp'] as $field) {
            $this->assertNull(
                $this->extract([$field => $secret]),
                "{$field} was inspected — it must never be."
            );
        }
    }

    public function test_the_packages_own_fields_are_never_inspected(): void
    {
        $this->assertNull($this->extract([
            '_unbotable_ts' => str_repeat('0123456789', 8),
        ]));
    }

    public function test_it_counts_links_and_names_their_domains(): void
    {
        $result = $this->extract([
            'message' => 'Great offer here https://Spam-Site.example/deal and also www.other.example plus '
                .'https://spam-site.example/again — worth a look, genuinely, please click through.',
        ]);

        $this->assertSame(3, $result['link_count']);
        $this->assertContains('spam-site.example', $result['link_domains']);
        $this->assertContains('other.example', $result['link_domains']);
        // Deduped and lowercased — the same domain twice is one domain.
        $this->assertSame(2, count($result['link_domains']));
    }

    /** The point of the whole class: numbers out, never the text. */
    public function test_the_text_itself_is_never_part_of_the_result(): void
    {
        $message = 'Please contact me about the invoice for order 12345, my number is 555-0199.';

        $result = $this->extract(['message' => $message.' '.$message]);

        $encoded = json_encode($result);
        $this->assertStringNotContainsString('invoice', $encoded);
        $this->assertStringNotContainsString('555-0199', $encoded);
        $this->assertSame(
            ['link_count', 'link_domains', 'content_hash', 'length'],
            array_keys($result)
        );
    }

    public function test_identical_text_fingerprints_identically(): void
    {
        $text = 'Buy discount widgets today, limited time only, act fast before they are gone.';

        $this->assertSame(
            $this->extract(['message' => $text])['content_hash'],
            $this->extract(['message' => $text])['content_hash'],
        );
    }

    /**
     * The reason this uses a locality-sensitive fingerprint rather than a plain
     * hash: a campaign swapping a filler word must not escape by doing so.
     */
    public function test_a_lightly_edited_message_stays_close(): void
    {
        $a = $this->extract(['message' => 'Buy discount widgets today, limited time only, act fast before they are gone.']);
        $b = $this->extract(['message' => 'Buy discount widgets now, limited time only, act fast before they are gone.']);
        $c = $this->extract(['message' => 'Hello, I wanted to ask about your opening hours and whether you deliver locally.']);

        $near = $this->distance($a['content_hash'], $b['content_hash']);
        $far = $this->distance($a['content_hash'], $c['content_hash']);

        $this->assertLessThan($far, $near, 'An edited variant should sit closer than unrelated text.');
    }

    public function test_length_is_bucketed_not_exact(): void
    {
        $result = $this->extract(['message' => str_repeat('a word here ', 30)]);

        $this->assertLessThanOrEqual(20, $result['length']);
        $this->assertGreaterThanOrEqual(0, $result['length']);
    }

    public function test_explicitly_configured_fields_are_used_verbatim(): void
    {
        config(['unbotable.content_fields' => ['subject']]);

        // Short enough that auto-detection would have skipped it.
        $result = $this->extract(['subject' => 'see https://x.example', 'body' => 'ignored entirely']);

        $this->assertSame(1, $result['link_count']);
    }

    private function distance(string $a, string $b): int
    {
        $x = hex2bin($a) ^ hex2bin($b);
        $n = 0;

        for ($i = 0; $i < strlen($x); $i++) {
            $n += substr_count(decbin(ord($x[$i])), '1');
        }

        return $n;
    }
}
