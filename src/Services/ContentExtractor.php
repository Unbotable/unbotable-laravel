<?php

namespace Unbotable\Laravel\Services;

use Illuminate\Http\Request;

/**
 * Derives spam signals from submitted text — WITHOUT the text ever leaving here.
 *
 * ── Why content at all ───────────────────────────────────────────────────
 *
 * A spammer can rotate IPs, fingerprints, user agents and timing infinitely and
 * cheaply. They cannot rotate the domain they are advertising, because
 * advertising it is the entire point of the exercise. Their goal constrains
 * them in a way their infrastructure never will, and that is a far stronger
 * position to attack from than fingerprinting.
 *
 * ── Why extraction happens locally ───────────────────────────────────────
 *
 * A contact form can contain a complaint, a phone number, medical details.
 * That is personal data in a way a canvas hash simply is not, and on a hosted
 * WordPress site it is someone else's customers' personal data on someone
 * else's infrastructure. So the prose is reduced to numbers here, on the
 * server that already legitimately holds it, and only the numbers travel:
 *
 *   link_count    how many links       (an integer)
 *   link_domains  where they point     (the spammer's own advertisement)
 *   content_hash  a locality-sensitive fingerprint for near-duplicate matching
 *   length        bucketed, not exact
 *
 * The raw text is never sent, never stored, never logged.
 *
 * One honest limitation: `content_hash` is a cross-site identifier for a piece
 * of text. That is precisely what makes it useful against a campaign blasting
 * the same message everywhere — and it means two sites could in principle learn
 * they received identical text. It is unkeyed, so someone holding a hash could
 * test a guessed message against it, which requires already knowing roughly what
 * was written. Weighed against catching campaigns, that is a trade worth making,
 * but it should be stated rather than glossed.
 */
class ContentExtractor
{
    /**
     * Never inspected, whatever the configuration says. Credentials and tokens
     * have no business being reduced to signals, and a stray match here would
     * be a far worse failure than missing some spam.
     */
    private const NEVER_INSPECT = [
        'password', 'password_confirmation', 'current_password', 'new_password',
        '_token', 'token', 'csrf', 'api_key', 'secret', 'otp', 'code', 'pin',
    ];

    private const MAX_DOMAINS = 10;

    /**
     * @return array<string, mixed>|null null when there is no meaningful text
     *                                   to judge, which is the common case on
     *                                   a login or a password reset.
     */
    public function extract(Request $request): ?array
    {
        $text = $this->gather($request);

        if ($text === '') {
            return null;
        }

        $links = $this->links($text);

        return [
            'link_count' => count($links),
            'link_domains' => array_slice(array_values(array_unique(
                array_map(fn ($l) => $this->domain($l), $links)
            )), 0, self::MAX_DOMAINS),
            'content_hash' => $this->fingerprint($text),
            // Bucketed rather than exact: the length of what someone wrote is
            // not something we need to the character.
            'length' => min(20, intdiv(mb_strlen($text), 100)),
        ];
    }

    /**
     * Collect the free-text fields worth looking at.
     *
     * Explicit configuration wins. Failing that, anything long enough to be
     * prose — which is the mode a generic form interceptor has to work in,
     * since it cannot know a site's field names in advance.
     */
    private function gather(Request $request): string
    {
        $configured = (array) config('unbotable.content_fields', []);

        $fields = $configured !== []
            ? $request->only($configured)
            : $request->all();

        $minLength = (int) config('unbotable.content_min_length', 40);
        $parts = [];

        foreach ($fields as $name => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            if ($this->isForbidden((string) $name)) {
                continue;
            }

            // With no explicit configuration, only inspect what looks like
            // prose. A username or an email address is not content.
            if ($configured === [] && mb_strlen($value) < $minLength) {
                continue;
            }

            $parts[] = $value;
        }

        return trim(implode("\n", $parts));
    }

    private function isForbidden(string $name): bool
    {
        $name = strtolower($name);

        foreach (self::NEVER_INSPECT as $forbidden) {
            if (str_contains($name, $forbidden)) {
                return true;
            }
        }

        // Anything the package itself put on the form.
        return str_starts_with($name, '_unbotable');
    }

    /** @return list<string> */
    private function links(string $text): array
    {
        preg_match_all('#\bhttps?://[^\s<>"\')]+#i', $text, $m);
        $links = $m[0];

        // Bare domains are links too, and spam leans on them to dodge naive
        // http:// matching.
        preg_match_all('#\b(?:www\.)[a-z0-9-]+\.[a-z]{2,}#i', $text, $m2);

        return array_merge($links, $m2[0]);
    }

    private function domain(string $link): string
    {
        $host = parse_url(
            str_starts_with(strtolower($link), 'http') ? $link : 'http://'.$link,
            PHP_URL_HOST
        );

        return strtolower(preg_replace('/^www\./', '', (string) $host) ?: '');
    }

    /**
     * Locality-sensitive fingerprint over word shingles.
     *
     * SimHash is the right tool HERE, which is worth saying explicitly given
     * this project's history: a previous design used it to group similar
     * *devices*, and grouping similar devices means grouping similar people,
     * which convicted real users for owning ordinary laptops. Similar *text* is
     * a different matter entirely — two people do not independently write the
     * same paragraph, but they absolutely do own the same laptop. Near-duplicate
     * detection is what the technique was built for.
     *
     * Shingling on word triples means changing a word or two moves the hash a
     * few bits rather than avalanching it, which is exactly how a campaign
     * rotating filler words gets caught.
     */
    private function fingerprint(string $text): string
    {
        // Strip punctuation, fold case, split on whitespace. preg_* can fail on
        // pathological input, so both failures are handled rather than cast
        // away — a cast here would quietly turn `false` into a shingle.
        $stripped = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? $text;
        $split = preg_split('/\s+/', mb_strtolower(trim($stripped)));

        $words = array_values(array_filter(
            $split === false ? [] : $split,
            static fn (string $w): bool => $w !== ''
        ));

        $shingles = [];
        $count = count($words);

        for ($i = 0; $i + 2 < $count; $i++) {
            $shingles[] = $words[$i].' '.$words[$i + 1].' '.$words[$i + 2];
        }

        // Too short to shingle — fall back to the words themselves.
        if ($shingles === []) {
            $shingles = $words;
        }

        $bits = array_fill(0, 64, 0);

        foreach ($shingles as $shingle) {
            $digest = hash('sha256', $shingle, true);

            for ($i = 0; $i < 64; $i++) {
                $byte = ord($digest[$i >> 3]);
                $bits[$i] += (($byte >> (7 - ($i & 7))) & 1) ? 1 : -1;
            }
        }

        $hex = '';
        for ($n = 0; $n < 64; $n += 4) {
            $nibble = 0;
            for ($b = 0; $b < 4; $b++) {
                $nibble = ($nibble << 1) | ($bits[$n + $b] > 0 ? 1 : 0);
            }
            $hex .= dechex($nibble);
        }

        return $hex;
    }
}
