# DEC-044 — Technical PHP range for the unreleased candidate

- **Decision ID:** `DEC-044`
- **Title:** Technical PHP range for the unreleased candidate
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-01`
- **Decision Authority:** The Project Owner directed this scope in [Issue #126](https://github.com/Maatify-ltd/php-persistence/issues/126#issuecomment-7308032057): the technical compatibility range ships in the same Draft PR #127 and branch, not in a follow-up. It supersedes the earlier "no change to `require.php` / `config.platform.php`" exclusion of [the first authorization](https://github.com/Maatify-ltd/php-persistence/issues/126#issuecomment-7300435748) only for the unpublished next-release candidate.
- **Scope / Concern:** The Composer PHP technical-compatibility metadata (`require.php`, `config.platform.php`) of the unreleased source candidate of `maatify/php-persistence`.
- **Supersedes:** —
- **Superseded By:** [DEC-058](./DEC-058-technical-php-range-without-interpreter-security-gate.md)
- **Canonical Contract / Current Owner:** [`composer.json`](../../composer.json) owns the declared range. The pinned [Composer Package Standard §15.1 and §23.3](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md#151-php-constraint) own its rules, and the pinned [PHP Runtime Security Standard](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) owns the security floors, which this decision does not touch.

## Context

[DEC-043](./DEC-043-standards-upgrade-to-028ae94.md) pinned the Standards that separate Composer technical compatibility from CI security qualification, and it kept the published `1.0.0` constraint `>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0` with `config.platform.php` `8.4.27`. Those patch bounds were security floors expressed as a Composer constraint. The pinned policy no longer requires that, and the Owner chose to correct the unreleased candidate in the same Draft PR.

## Decision

- Set `require.php` to `^8.4` and `config.platform.php` to `8.4.0` for the unreleased candidate. `config.platform.php` equals the lowest version that `require.php` admits ([§23.3](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md)) and is solver emulation only.
- PHP 8.4, 8.5 and 8.6 are the verified minors. Forward eligibility inside PHP major 8 is not a support or security claim about an unverified version.
- Keep every actual-runtime security gate, the recorded evidence handling and the dependency policy unchanged. The CI still fails closed below PHP 8.4.28 and 8.5.13. No new numeric PHP 8.6 floor, exact-patch pin or security mechanism is added.
- Leave the published `v1.0.0` and `v1.0.0-rc.2` artifacts and metadata immutable. This decision allocates no version, tag, publication, merge or consumer adoption.
- Public Contract Evolution classification: `NON_BREAKING`. The change only widens Composer eligibility. Every PHP version admitted by the published `1.0.0` constraint (`>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0`) is also admitted by `^8.4`, `^8.4` is the constraint of `v1.0.0-rc.2`, and no public API, behavior or runtime requirement changes.

## Rationale

A library cannot follow each upstream security release through its public constraint. Security qualification belongs to the CI gate and to the Host that runs the code, so the declared range states only what the code technically supports. The evidence for the lowest bound is real Composer resolution, with the platform emulated at `8.4.0`, of the complete root lowest graph and of an isolated production consumer, and executed Unit tests on security-qualified interpreters. Syntax, API and solver evidence is not a claim that every newly admitted old patch was executed.

## Consequences

- The Composer constraint check (`composer verify:php-constraint`) rejects 8.3 and 9.0 and accepts 8.4.0, 8.4.26, 8.4.27, 8.5.0, 8.5.11, 8.5.12, 8.6.0 and 8.7.0 in isolated, non-executing manifests.
- README, the CI documentation and the Unreleased CHANGELOG state the source range apart from published Stable `1.0.0`, which keeps its own requirements.
- DEC-043's "keep the published constraint" wording applies to the published artifact and is reconciled to point here for the candidate. DEC-041 on #125 and all earlier authority are untouched.
- Before Release Qualification, Owner Release Authorization and Publication, the pin is reconciled under [PHP Runtime Security §4](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md). This decision carries no release, merge or HOLD-lift authority.
