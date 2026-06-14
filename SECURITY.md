# Security Policy

Unbotable is a bot- and spam-protection tool, so the most valuable bug reports
are **bypasses** — ways to get a bot past the middleware, forge or replay a
token, defeat the honeypot or timing floor, or otherwise make a "block" not
block. We take those seriously and would much rather hear about them privately.

## Reporting a vulnerability

**Please do not open a public GitHub issue for a security problem.** A public
issue is a working exploit handed to every site using the package.

Instead, email **unbotable@poweredbytomorrow.com** with:

- a description of the issue and its impact,
- steps (or a proof of concept) to reproduce it,
- the package version and Laravel/PHP versions you tested.

We'll acknowledge your report, work with you on a fix, and credit you in the
release notes if you'd like.

## Scope

In scope: the package's token validation, replay throttle, honeypot and
timestamp floors, PoW verification, and anything that lets an automated request
be treated as human.

Out of scope: the behaviour of the central Unbotable service itself (report
those to the same address), and issues that require an already-compromised host
application.

## Alpha caveat

Unbotable is in **early alpha**. It is built to **fail open** — it will never
block a real user because of its own bug — which also means a determined bot may
get through today. Treat it as defence-in-depth, not a guarantee, and pin an
exact version in production until a stable release.
