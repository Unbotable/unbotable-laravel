<?php

return [
    // URL of the Unbotable service. Tokens are verified against its public key.
    // No account or API key needed — just point here and install the package.
    'url' => env('UNBOTABLE_URL', 'https://unbotable.com'),

    // What to do when a request is blocked
    //   fake_success  — redirect with a session flag; the view shows a success message
    //   abort         — throw a 422 (use for APIs or login forms)
    //   log_only      — let the request through but log it (useful during rollout)
    'on_block' => env('UNBOTABLE_ON_BLOCK', 'fake_success'),

    // Where to redirect on fake_success (null = redirect()->back())
    'fake_success_redirect' => env('UNBOTABLE_FAKE_SUCCESS_REDIRECT'),

    // Session key set when fake_success fires — check this in your view to show success UI
    'fake_success_key' => '_unbotable_ok',

    // Name of the honeypot field rendered by @unbotableHoneypot. Checked
    // server-side: if it comes back filled, the request is blocked outright.
    'honeypot_field' => '_unbotable_hp',

    // @unbotableTimestamp — the JS-free, Unbotable-independent timing floor.
    'timestamp_field' => '_unbotable_ts',
    // Submissions faster than this many seconds are treated as bots.
    'min_submit_seconds' => (int) env('UNBOTABLE_MIN_SUBMIT_SECONDS', 2),

    // What to do when the browser reports Unbotable was unreachable (outage).
    // Distinct from a real block verdict — a genuine block always blocks.
    //   open   — allow + log; rely on the local honeypot + timestamp floor
    //   closed — block as if suspicious
    'on_unreachable' => env('UNBOTABLE_ON_UNREACHABLE', 'open'),

    // Field unbotable.js sets when assess() fails/times out.
    'status_field' => '_unbotable_status',

    // Replay-throttle: how many times a single token may be used before it's
    // rejected. Tolerates legit re-submits / SPA retries; kills mass replay.
    // Tracked in this app's own cache, so it works even if Unbotable is down.
    'replay_max_uses' => (int) env('UNBOTABLE_REPLAY_MAX_USES', 3),

    // Score thresholds — keep in sync with the Unbotable service
    'thresholds' => [
        'pass' => (int) env('UNBOTABLE_THRESHOLD_PASS', 30),
        'challenge' => (int) env('UNBOTABLE_THRESHOLD_CHALLENGE', 70),
    ],
];
