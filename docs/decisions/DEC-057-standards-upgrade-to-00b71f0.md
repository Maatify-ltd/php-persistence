# DEC-057 — Selective pinned standards upgrade to 00b71f0

- **Decision ID:** `DEC-057`
- **Title:** Selective pinned standards upgrade to 00b71f0
- **Status:** `ACTIVE`
- **Date:** `2026-12-23`
- **Decision Authority:** The Project Owner directed this upgrade on 2026-12-23. The direction is recorded on [pull request #152](https://github.com/Maatify-ltd/php-persistence/pull/152), which carries this record.
- **Scope / Concern:** The local Selective Pinned Adoption and Operational Assets for the standalone `maatify/php-persistence` library at `/`.
- **Supersedes:** [DEC-056](./DEC-056-standards-upgrade-to-8e44983.md)
- **Superseded By:** —
- **Canonical Contract / Current Owner:** [STANDARDS_MANIFEST.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) owns the pin and asset inventory. The pinned [Standards Adoption Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md) owns the adoption mechanism. The pinned [Composer Package Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md) §26 owns the archive rule.

## Context

[DEC-056](./DEC-056-standards-upgrade-to-8e44983.md) pinned `8e44983ec6bdb63f53769f79ce137a1c530cad61`. Central [DEC-076](https://github.com/Maatify-ltd/php-engineering-standards/blob/00b71f00231aaaca820703f40e429093cfebee2c/docs/decisions/DEC-076-PHP-INTERPRETER-SECURITY-PROJECT-OWNERSHIP.md) has since limited PHP interpreter security to Deployable Project Hosts and removed it from the CI, release qualification and publication of reusable packages. The central commit that carries it, `00b71f00231aaaca820703f40e429093cfebee2c`, passed its governance check. The only other central commit since the previous pin changes a workflow file.

## Decision

- Pin `Maatify-ltd/php-engineering-standards` at `00b71f00231aaaca820703f40e429093cfebee2c` (tree `8ebfbde673b0f2cb2f8bf1a966af7955b04d34c7`), an exact commit and not a floating `main`.
- Keep both activations at `/`. `composer-package` moves from `6.0.0` to `7.0.0`, which no longer composes the PHP Runtime Security Standard; `repository-governance` stays at `4.0.0`. Stage 1 yields thirteen candidates and Stage 2 twelve applicable Standards. External Provider Verification §1 still excludes this root. No Additional Standards, mixed pins or exceptions.
- Remove the local copy of the PHP Runtime Security Standard. It is no longer a candidate, and its §1 now excludes a standalone reusable package, so Adoption §§2 and 7.1 do not allow a copy. No applicable Standard links to it.
- Four pinned files change, each under a new version, and eleven are byte-identical. All fifteen local files equal the upstream blobs at the Adoption Commit, and every relative reference closes within the pinned set except the Profile's structural reference to the excluded External Provider Verification candidate and illustrative links inside code examples, as before.
- Keep the same Operational Assets: eleven Skills, their Claude adapters and the governance helper. The `maatify-package-development` and `maatify-release-publication` Skills change; the other twenty-one assets are byte-identical. The Skills for Host modules, Independent Bases and external provider contracts are still not adopted.
- Carry forward the archive alignment of DEC-056: `AGENTS.md`, `.agents/`, `.claude/` and `docs/php-engineering-standards/` stay out of the package archive, and Release Artifact Verification keeps its checks.
- The effect on the local CI and on the declared PHP range is decided separately in [DEC-058](./DEC-058-technical-php-range-without-interpreter-security-gate.md).
- Links in earlier Decision Records to the removed file and to the renamed CI Workflow §7.1 heading now point to the last `main` commit that contains them. Their recorded wording is unchanged.

### Pinned file inventory

Every row was compared with the exact upstream blob at the Adoption Commit.

| Exact upstream path | Previous | Version | Git blob | State |
| --- | ---: | ---: | --- | --- |
| `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md` | `5.1.0` | `5.1.0` | `d7de971d042630af7c21e35a53581819050fc727` | unchanged |
| `standards/STANDARDS_ADOPTION_STANDARD_AR.md` | `5.1.0` | `5.1.0` | `4352c3e12cc0d1249e114ce18d3a07ec78eb3e0e` | unchanged |
| `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md` | `14.0.0` | `14.0.0` | `b4c5e52ecedb7f1644054f45052eb98faca1afac` | unchanged |
| `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` | `1.2.0` | `1.2.0` | `681950fe4251f4c55efa512e10c91812fd450c9c` | unchanged |
| `standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md` | `1.1.0` | `1.1.0` | `0288b2c78892f293da008f241637d96867305d4d` | unchanged |
| `standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` | `3.1.1` | `3.1.1` | `fa7a2758dcee6748fe4ab10a8b69ef177053c885` | unchanged |
| `standards/packages/CI_WORKFLOW_STANDARD.md` | `10.2.0` | `10.3.0` | `be81fb6520829f635806c1b0296b812e723dcea9` | changed |
| `standards/packages/COMPOSER_PACKAGE_STANDARD.md` | `11.0.0` | `11.1.0` | `29ac9b9bbc0b8f9277db1f5f23cbae8e0b474718` | changed |
| `standards/packages/LIBRARY_PRESENTATION_STANDARD.md` | `7.1.0` | `7.1.0` | `58a9fe9e9f2550f799dbbefcfecbb96110512b95` | unchanged |
| `standards/packages/PACKAGE_BUILDING_STANDARD.md` | `7.2.1` | `7.3.0` | `44f76e3e9e308ff9e17de3bd2b0d17c907744f9c` | changed |
| `standards/php/PHP_CODING_STYLE_STANDARD.md` | `1.1.0` | `1.1.0` | `e4b32046b705f9758c19f5d889fa46a328de007f` | unchanged |
| `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md` | `1.0.0` | — | — | removed |
| `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md` | `1.0.0` | `1.0.0` | `92864c0a696af4b571bb9ba8fdd527be9d076d33` | unchanged |
| `standards/profiles/COMPOSER_PACKAGE_PROFILE.md` | `6.0.0` | `7.0.0` | `2f578b162ec6b02e44dce1a3d3d217b81e93b479` | changed |
| `standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md` | `4.0.0` | `4.0.0` | `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed` | unchanged |
| `standards/testing/TESTING_STANDARD.md` | `5.2.0` | `5.2.0` | `7f3b0b3422c4adba258c0ddd8caf26e0a1a94422` | unchanged |

The Operational Assets, with their SHA-256, are listed in the Manifest.

## Rationale

The upgrade keeps the pin exact and limited to rules that apply to this library. Following the central change promptly also avoids a CI that stops for PHP releases the library does not control.

## Consequences

- The previous adoptions and their blob identities remain historical evidence under DEC-056, DEC-046, DEC-043, DEC-042, DEC-029 and DEC-003. Dated conformance evidence under `tests/evidence/` keeps the pin it was produced for.
- Published artifacts and their qualification evidence are unchanged. No central Decision or test is copied, and no Freeze is claimed.
- This upgrade does not qualify a release. This decision carries no merge, release, consumer adoption or HOLD-lift authority.
