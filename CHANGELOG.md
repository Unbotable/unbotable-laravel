# Changelog

All notable changes to `unbotable/unbotable-laravel` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.1.0] - Alpha

Initial public alpha.

### Added
- `unbotable` route middleware that verifies a signed Unbotable token and enforces
  the verdict (`fake_success` / `abort` / `log_only`).
- Blade directives: `@unbotableJs`, `@unbotableHoneypot`, `@unbotableTimestamp`,
  `@unbotableWire`.
- Vue/Inertia `useUnbotable` composable.
- Local-only defences that work even when the service is unreachable: honeypot
  field and a JS-free timing floor.
- Token replay throttle, fail-open handling, and publishable config.

[Unreleased]: https://github.com/unbotable/unbotable-laravel/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/unbotable/unbotable-laravel/releases/tag/v0.1.0
