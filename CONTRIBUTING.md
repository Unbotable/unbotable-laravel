# Contributing

Thanks for helping improve Unbotable! Contributions are welcome.

## Before you open a PR

Run the same checks CI runs — all three must be green:

```bash
composer test      # PHPUnit suite
composer lint      # Laravel Pint (code style)  —  composer fix to auto-format
composer analyse   # PHPStan (level 8)
```

Add or update tests for any behaviour you change. The middleware decision logic
(`src/Middleware/ValidateUnbotableToken.php`) is the most important thing to keep
covered.

## Guidelines

- **Keep the privacy promise.** Unbotable never collects, stores, or logs data
  that identifies a person. A change that weakens that won't be merged.
- **Fail open.** The package must never hard-block a real user because of its own
  error or an outage of the service. Preserve that.
- Match the existing code style (Pint enforces it) and keep changes focused.

## Reporting bugs and vulnerabilities

- Regular bugs: open an issue using the template.
- **Security issues / bypasses:** do **not** open a public issue — see
  [SECURITY.md](SECURITY.md).

## Versioning

This package follows [Semantic Versioning](https://semver.org). It's currently in
`0.x` alpha, so minor releases may include breaking changes until `1.0`.
