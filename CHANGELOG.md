# Changelog

All notable changes to `unbotable/unbotable-laravel` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0]

The decision moves to the service. This release is **not** backward compatible
with a pre-0.2 Unbotable service, and a pre-0.2 package will silently fail
against a 0.2 service — upgrade both.

### Changed
- **The middleware no longer reaches its own verdict.** It gathers evidence
  (honeypot, timing, token reuse, optional content signals) and asks the service
  to decide via `POST /api/verdict`. It may allow on the service's signed
  say-so; it never denies on its own, except during an outage it detected
  itself. Evidence one site gathers now protects every other site.
- A clean signed `pass` with nothing to report short-circuits with **no network
  call**, keeping the common path local.
- Blade directives now compile to per-render PHP instead of literal HTML.
  Previously `@unbotableTimestamp` baked one `time()` value into the cached
  compiled view — behind `view:cache` that meant deploy time — so the JS-free
  timing floor silently never fired in production.
- A denial the visitor can fix by retrying (too fast, token reused) now says so
  instead of faking success at them.
- `@unbotableHoneypot` and `@unbotableWire` honour `honeypot_field`; previously
  they hardcoded the name while the middleware read config, so changing it
  disarmed the trap.
- `ext-sodium` is now declared. It was always required, and its absence raised
  an `Error` the existing handler could not catch.

### Added
- `UNBOTABLE_SITE_ID`, so a device's reach across the network can be counted.
- `@unbotableTimestampMeta` — the timing floor for SPA forms, which never see a
  hidden input in the DOM. Without it an Inertia site has no timing floor at all.
- Content signals (`UNBOTABLE_INSPECT_CONTENT`): link count, link domains and a
  locality-sensitive fingerprint, all derived **on your server**. The text never
  leaves it.
- `on_missing_token` — a submission with no token is usually a visitor with
  JavaScript disabled, and now gets told so rather than a silent fake success.
- A 60-second cooldown on public-key refetches. Previously every unverifiable
  token triggered an outbound request, so junk tokens turned a spammed site into
  a client hammering the service.

### Removed
- **`_unbotable_status`.** It was a form field the browser controlled, and
  posting `_unbotable_status=unreachable` with no token walked past the entire
  system. Reachability is now established server-side.
- Proof-of-work and `PowVerifier`. At the only difficulty that cost an attacker
  anything measurable it froze a real browser for minutes — the asymmetry ran
  backwards. Replaced by a continuity check the service verifies.
- `resources/views/honeypot.blade.php`, which was never registered and so never
  resolvable.

## [0.1.0] - Alpha

Initial public alpha.

### Added
- `unbotable` route middleware that verifies a signed Unbotable token and enforces
  the verdict (`fake_success` / `abort` / `log_only`).
- Blade directives: `@unbotableJs`, `@unbotableHoneypot`, `@unbotableTimestamp`,
  `@unbotableWire`.
- Vue/Inertia `useUnbotable` composable.
- Local-only defenses that work even when the service is unreachable: honeypot
  field and a JS-free timing floor.
- Token replay throttle, fail-open handling, and publishable config.

[Unreleased]: https://github.com/unbotable/unbotable-laravel/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/unbotable/unbotable-laravel/releases/tag/v0.2.0
[0.1.0]: https://github.com/unbotable/unbotable-laravel/releases/tag/v0.1.0
