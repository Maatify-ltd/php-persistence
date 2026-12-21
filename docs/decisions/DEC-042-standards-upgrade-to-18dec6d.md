# DEC-042 — Selective pinned standards upgrade to 18dec6d

- **Decision ID:** `DEC-042`
- **Title:** Selective pinned standards upgrade to 18dec6d
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-01`
- **Decision Authority:** The Project Owner authorized this local upgrade explicitly on 2026-12-01, [recorded in Issue #126](https://github.com/Maatify-ltd/php-persistence/issues/126). The [central Owner Version Finalization](https://github.com/Maatify-ltd/php-engineering-standards/issues/224#issuecomment-7293065539) records the five finalized versions at `18dec6dd08b9dfb46cc51873b70e66a61d6541b5`; it authorizes no consumer upgrade by itself.
- **Scope / Concern:** The local Selective Pinned Adoption for the standalone `maatify/php-persistence` library at `/`.
- **Supersedes:** [DEC-029](./DEC-029-selective-pinned-standards-upgrade.md)
- **Superseded By:** [DEC-043](./DEC-043-standards-upgrade-to-028ae94.md)
- **Canonical Contract / Current Owner:** [STANDARDS_MANIFEST.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) owns the pin inventory. The pinned [Standards Adoption Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md) owns the adoption mechanism.

## Context

[DEC-029](./DEC-029-selective-pinned-standards-upgrade.md) pinned `c1dbb2da062a35c45638abf2bcb2ae210140eb5d`. The central repository has since finalized new versions of six pinned Standards, including Composer Package `9.0.0` with raised PHP security patch floors. The pinned AI Collaboration Workflow §7.1 forbids a silent upgrade inside an ordinary engineering task, so WU-W ([PR #125](https://github.com/Maatify-ltd/php-persistence/pull/125)) is on hold until this upgrade is merged.

## Decision

- Pin `Maatify-ltd/php-engineering-standards` at `18dec6dd08b9dfb46cc51873b70e66a61d6541b5` (tree `c35e0c911e7f959fa1cdc83d7f55bf5ec2a99b90`). Keep both activations at `/` with `composer-package` `5.0.0` and `repository-governance` `4.0.0`, whose manifests are byte-identical at both commits.
- Resolve the same twelve applicable Standards. The candidate set is unchanged, and External Provider Verification remains outside it by its canonical applicability.
- Adopt with no Additional Standards, Operational Assets, mixed pins, or exceptions.

| Exact upstream path | Previous | Version | Git blob |
| --- | ---: | ---: | --- |
| `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md` | `5.0.0` | `5.0.0` | `c1bbc75d7de3c66bc56f1a42ee7b90dbe9366f45` |
| `standards/STANDARDS_ADOPTION_STANDARD_AR.md` | `5.0.2` | `5.0.2` | `2d9849361ff3b99561b7cb4cb40e11e70dd2e190` |
| `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md` | `13.0.0` | `13.0.0` | `18ead6a9b173133eb9c3aee6d11b1e6b117180ca` |
| `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` | `1.0.0` | `1.0.0` | `1f6b977dc308e369d5bc8ee93a37a5553e35d10d` |
| `standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md` | `1.0.0` | `1.0.0` | `2c21ee8b3611eb234641bb3c9640ee3ccc756e5f` |
| `standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` | `3.1.1` | `3.1.1` | `fa7a2758dcee6748fe4ab10a8b69ef177053c885` |
| `standards/packages/CI_WORKFLOW_STANDARD.md` | `7.0.0` | `9.0.0` | `9544d35b016432594fc6a48301cc27f99c9e4232` |
| `standards/packages/COMPOSER_PACKAGE_STANDARD.md` | `8.0.0` | `9.0.0` | `ab9879cf51c742a59222f5cf8f64b5bbbf625278` |
| `standards/packages/LIBRARY_PRESENTATION_STANDARD.md` | `7.0.0` | `7.0.1` | `83a25ab15baab1acc2e52a2f773c0a5ca2faf712` |
| `standards/packages/PACKAGE_BUILDING_STANDARD.md` | `6.0.0` | `7.1.0` | `be526238d2cb1dce84d9bef0137327c93be94eaf` |
| `standards/php/PHP_CODING_STYLE_STANDARD.md` | `1.0.2` | `1.0.3` | `1f3581b9e98ee336fac01847a86f71d094db97f9` |
| `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md` | `1.0.0` | `1.0.0` | `92864c0a696af4b571bb9ba8fdd527be9d076d33` |
| `standards/profiles/COMPOSER_PACKAGE_PROFILE.md` | `5.0.0` | `5.0.0` | `9c7930b8cc7cf60af348db93920ecea207a6644a` |
| `standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md` | `4.0.0` | `4.0.0` | `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed` |
| `standards/testing/TESTING_STANDARD.md` | `3.0.0` | `5.0.0` | `f2ab8669841fccbbc2bc05c7eb9a077dee0d2120` |

## Rationale

The selected snapshot carries the centrally finalized security floors, the shared PDO consumption policy extended to Transaction and matched UPDATE, the release presentation proof contract and its testing classes, and the coding-style verification clarification. Resolving the unchanged Profiles against this exact commit keeps the pin reproducible and limited to the rules applicable to this library.

## Consequences

- The previous adoption and its blob identities remain historical evidence under DEC-029 and DEC-003. Dated conformance evidence under `tests/evidence/` keeps the pin it was produced for.
- Existing published versions keep their declared compatibility. Under [Composer Package §15.1](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md#151-php-constraint), a change of the PHP constraint to the §15.1.1 floors belongs to an approved release boundary of this package and needs its own Owner decision.
- The release presentation proof contract ([CI Workflow §2.5.1–§2.5.6](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#25-release-artifact-verification), [Testing §4.5](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/testing/TESTING_STANDARD.md)) applies to the next release qualification. Its package verification profile, verifier changes, regression specimen classes and the reviewer-designation Decision Record are separate work with their own Owner decisions.
- This decision carries no merge, release, consumer adoption or HOLD-lift authority.
