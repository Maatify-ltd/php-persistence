# Contributing

## Package identity and boundaries

`maatify/php-persistence` is a standalone Composer package (root namespace `Maatify\PhpPersistence\`) offering three independent capabilities over a caller-supplied `PDO` connection: Transaction, Pagination, and Ordering. See [PHP_PERSISTENCE_PACKAGE_REFERENCE.md §1](PHP_PERSISTENCE_PACKAGE_REFERENCE.md#1-purpose-and-boundaries) for what it explicitly does **not** do (no connection factory, no ORM, no schema ownership, no HTTP/host logic). It is a separate package from the published `maatify/persistence`; see [docs/decisions/DEC-005-coexistence-with-legacy-package.md](docs/decisions/DEC-005-coexistence-with-legacy-package.md).

This repository is governed: engineering process, Git permissions, and acceptance gates follow [AGENTS.md](https://github.com/Maatify-ltd/php-persistence/blob/main/AGENTS.md) and the pinned standards under [docs/php-engineering-standards/](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md), and durable architectural/scope decisions are recorded under [docs/decisions/](docs/decisions/DECISIONS_INDEX.md). Read the applicable `ACTIVE` decisions before proposing a change that touches architecture, public API, or database-support claims.

## Ways to contribute

- Bug reports and reproductions (not security vulnerabilities — see [Reporting a security issue](#reporting-a-security-issue) below).
- Documentation fixes where this repository's documentation disagrees with the actual source or tests.
- Test coverage for an existing, undertested behavior.
- Proposed changes to Transaction, Pagination, or Ordering, within the boundaries in the Package Reference.

A GitHub issue is not required before every change; open one when you want to discuss scope or get feedback before investing in an implementation.

## Architecture and scope discussion

A change that would alter the public API, add a new capability, change a documented behavior contract, or change a database-support claim is a **Material Decision** under [docs/php-engineering-standards/standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) and needs a durable decision record, not just code review. Open an issue describing the change and its rationale before submitting such a pull request, so the architectural question is settled before the implementation is.

## Local verification

The commands below cover local setup and verification; see [docs/architecture/CI_AND_INTEGRATION.md](docs/architecture/CI_AND_INTEGRATION.md) for the full local/CI parity table.

```bash
composer update --prefer-stable --no-progress   # ordinary development setup, under the declared platform emulation (config.platform.php 8.4.0)
composer validate --strict
composer verify:php-constraint  # Composer solver checks for the declared PHP boundaries
composer check-platform-reqs
composer dump-autoload --optimize --strict-psr
php scripts/dependency-audit.php # Composer 2.10+ and a freshly resolved composer.lock
composer analyse               # PHPStan, level max, zero errors, no baseline
composer format:check          # full code-style check on PHP 8.4 or 8.5, non-mutating
composer syntax                # lints PHP in src/, tests/, scripts/, examples/, harness/, docs/, and root .php-cs-fixer.php
composer whitespace             # git diff --check
composer test:unit             # no Docker needed
composer test:regression       # no Docker needed
composer test:integration      # needs Docker; starts a disposable MySQL/MariaDB service
composer examples:smoke        # needs Docker; runs standalone examples against a real engine
composer test:consumer         # needs Docker; two fresh external Composer verification runs
actionlint .github/workflows/*.yml
```

The ordinary `composer update` above resolves under `config.platform.php` `8.4.0`, so it is not the CI latest-compatible resolution. To reproduce the CI resolutions, use the repository script in a **disposable checkout or workspace**, because the `latest` mode edits `composer.json` (it unsets `config.platform.php` so that the emulation cannot mask a newer compatible dependency) and must never be committed:

Run each mode in **its own clean disposable workspace**, never one after the other in the same one. The `latest` mode unsets `config.platform.php` and the `lowest` mode does not restore it, so running `lowest` after `latest` would resolve against the actual platform instead of the declared technical minimum. If you must reuse a workspace, restore the exact committed `composer.json` first.

```bash
# workspace 1: a clean disposable checkout
bash scripts/resolve-dependencies.sh latest   # effective actual platform
php scripts/dependency-audit.php

# workspace 2: another clean disposable checkout
bash scripts/resolve-dependencies.sh lowest   # declared technical minimum
php scripts/dependency-audit.php
```

The committed manifest stays as it is, and no `composer.lock` is tracked.

On PHP 8.6, run `php scripts/check-per-cs-3-1.php` for the independent PER-CS 3.1 check. PHP CS Fixer runs on PHP 8.4 and 8.5 under [DEC-028](docs/decisions/DEC-028-php-cs-fixer-host-separation-for-php-86.md).

For the exact release target and archive commands, see [Release Artifact Verification](docs/guides/RELEASE_ARTIFACT_VERIFICATION.md).

`composer format` (without `:check`) applies PER-CS 3.1 fixes; do not commit an automatic reformat of code you did not otherwise touch.

### Test and Integration requirements

- A behavior change needs a test that would fail without it, at the narrowest layer that actually proves it (Unit, Regression, or Integration) — see [docs/php-engineering-standards/standards/testing/TESTING_STANDARD.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/testing/TESTING_STANDARD.md).
- A change to Transaction, Pagination, or Ordering's actual database behavior needs real-database Integration evidence, not only a mocked/scripted PDO. `composer test:integration` requires Docker and starts a disposable MySQL or MariaDB service from `compose.integration.yaml`; it never requires repository secrets.
- Do not weaken, remove, or silently skip an existing test or assertion to make a change pass.

### `composer.lock` policy

This package does not commit `composer.lock`. CI resolves both `latest` and `lowest` compatible dependency sets on every run (see the `compat` job in [.github/workflows/ci.yml](https://github.com/Maatify-ltd/php-persistence/blob/main/.github/workflows/ci.yml)) so that the declared `composer.json` constraints — not a single frozen resolution — are what gets verified. Do not add a committed lock file in a pull request.

## Pull request expectations

- Keep a pull request to one coherent change; include its own tests and any directly affected documentation in the same change rather than splitting them across separate pull requests.
- Describe the change, its rationale, and which local commands above you ran.
- All applicable CI gates (workflow lint, static checks, compatibility matrix, Integration, example smoke, consumer verification, and release artifact verification) must pass before a merge is considered; CI gating and Git/merge permissions follow [AGENTS.md](https://github.com/Maatify-ltd/php-persistence/blob/main/AGENTS.md) and the pinned `AI_COLLABORATION_WORKFLOW_AR.md`/`GITHUB_PHASE_STACK_WORKFLOW_AR.md` — in particular, merges require explicit Owner authorization.

## Reporting a security issue

Do not open a public issue for a security vulnerability. See [SECURITY.md](SECURITY.md) for the private reporting channel.

## License

By submitting a contribution, you grant Maatify Ltd. a perpetual, worldwide, non-exclusive, royalty-free, and irrevocable license to use, copy, modify, distribute, sublicense, and relicense your contribution, and you confirm that you have the right to grant it. Contributing does not give you a license to use the software; you still need the free license described in [LICENSE](LICENSE) (Maatify Proprietary License).

Maatify Ltd. authorizes you to copy, modify, and create derivative works of this software only as needed to prepare and submit a contribution to this repository.
