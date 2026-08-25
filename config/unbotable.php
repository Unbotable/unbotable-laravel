<?php

return [
    // URL of the Unbotable service. Tokens are verified against its public key,
    // and submissions are decided by it. No account or API key needed.
    'url' => env('UNBOTABLE_URL', 'https://unbotable.com'),

    // Identifies this site to the service. Lets one device's reach across the
    // fleet be measured — a real device belongs to a person with business on a
    // handful of sites, not a hundred. Any stable string; it is an identifier,
    // not a credential, and the service treats an unknown one as unjudgeable
    // rather than suspicious.
    'site_id' => env('UNBOTABLE_SITE_ID'),

    // What to do when the service DENIES a request.
    //   fake_success  — redirect with a session flag; the view shows a success message
    //   abort         — throw a 422 (use for APIs or login forms)
    //   log_only      — let the request through but log it (useful during rollout)
    'on_block' => env('UNBOTABLE_ON_BLOCK', 'fake_success'),

    // What to do when a submission arrives with NO token at all.
    //
    // Deliberately separate from on_block, because the cause is usually
    // different: a bot posting straight at the endpoint, or a real person with
    // JavaScript disabled. Silently faking success for the second case leaves
    // someone staring at a form that quietly did nothing.
    //   require_js — a plain validation error saying JavaScript is required
    //   block      — treat it exactly like a denial (uses on_block)
    //   log_only   — let it through and log
    'on_missing_token' => env('UNBOTABLE_ON_MISSING_TOKEN', 'require_js'),

    // Shown to someone whose submission arrived with no token while the service
    // was reachable — in practice, a visitor with JavaScript disabled.
    'missing_token_message' => 'JavaScript is required to submit this form. Please enable it and try again.',

    // Which validation key that message is attached to. Scaffolds only render
    // the error keys they know about — a stock Breeze login renders `email` and
    // `password` and nothing else — so an error keyed on our own field name
    // would be silently invisible. Point this at a field your form displays,
    // or leave it null and rely on the `status` flash, which most Laravel auth
    // scaffolds already render.
    'missing_token_error_field' => env('UNBOTABLE_MISSING_TOKEN_ERROR_FIELD'),

    // Shown when a submission is denied for a self-healing reason — faster than
    // the timing floor, or a token reused too many times. The same person
    // succeeds on their next attempt, so they get told rather than fooled.
    'retry_message' => 'That was submitted a little too quickly. Please try again.',

    // Where to redirect on fake_success (null = redirect()->back())
    'fake_success_redirect' => env('UNBOTABLE_FAKE_SUCCESS_REDIRECT'),

    // Session key set when fake_success fires — check this in your view.
    'fake_success_key' => '_unbotable_ok',

    // ── Field names ──────────────────────────────────────────────────────────
    // All of these are read from config everywhere they are used — the
    // directives, the composable and the middleware. Changing one here changes
    // it consistently.
    'honeypot_field' => '_unbotable_hp',
    'timestamp_field' => '_unbotable_ts',
    'token_field' => '_unbotable_token',
    'challenge_field' => '_unbotable_challenge',

    // Submissions faster than this many seconds are reported as a timing
    // violation. A form with no @unbotableTimestamp reports nothing, and the
    // service treats that as unjudgeable rather than as a violation.
    'min_submit_seconds' => (int) env('UNBOTABLE_MIN_SUBMIT_SECONDS', 2),

    // What to do when WE cannot reach the service.
    //
    // Note "we" — this is our own observation, made server-side. It used to be
    // read from a form field the browser sent, which meant any bot could post
    // `_unbotable_status=unreachable` and walk straight past the whole system.
    // That field is gone.
    //   open   — allow + log; the local honeypot and timing floor still apply
    //   closed — deny as if suspicious
    'on_unreachable' => env('UNBOTABLE_ON_UNREACHABLE', 'open'),

    // How long to wait for a decision before treating the service as down.
    // This sits on the submit path, so it is deliberately short.
    'verdict_timeout' => (int) env('UNBOTABLE_VERDICT_TIMEOUT', 3),

    // ── Content signals ─────────────────────────────────────────────────
    //
    // Spam exists to place a link, and a spammer cannot rotate the domain they
    // are advertising the way they rotate everything else. That makes content
    // the strongest signal available against form spam — and the most sensitive,
    // so the text is reduced to numbers on THIS server and only the numbers are
    // sent. See ContentExtractor.
    //
    // Off by default: a login form has nothing worth inspecting, and this should
    // be switched on deliberately for forms that carry free text.
    'inspect_content' => (bool) env('UNBOTABLE_INSPECT_CONTENT', false),

    // Which fields hold free text. Leave empty to auto-detect anything long
    // enough to be prose — the mode a generic form interceptor has to use, since
    // it cannot know a site's field names in advance. Naming them is better
    // where you can. Credentials and tokens are never inspected either way.
    'content_fields' => [],

    // Minimum length before an auto-detected field counts as prose.
    'content_min_length' => (int) env('UNBOTABLE_CONTENT_MIN_LENGTH', 40),

    // Replay-throttle: how many times a single token may be used before it is
    // reported as replayed. Tolerates legitimate re-submits and SPA retries.
    // Counted in this app's own cache, so it works during an outage.
    'replay_max_uses' => (int) env('UNBOTABLE_REPLAY_MAX_USES', 3),
];
