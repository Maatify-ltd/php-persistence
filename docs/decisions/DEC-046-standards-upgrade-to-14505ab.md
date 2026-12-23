# DEC-046 — Selective pinned standards upgrade to 14505ab

- **Decision ID:** `DEC-046`
- **Title:** Selective pinned standards upgrade to 14505ab
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-02`
- **Decision Authority:** The Technical Lead assignment on [PR #130](https://github.com/Maatify-ltd/php-persistence/pull/130#issuecomment-7332977813) directs this upgrade on the Project Owner's direction to resume after the central merge. The central change is [Standards #232](https://github.com/Maatify-ltd/php-engineering-standards/pull/232), merged and reconciled at `14505abd4e3790a02c0e0830aa3bd273ebbc0e70`, with its exact-main CI and [post-merge verification](https://github.com/Maatify-ltd/php-engineering-standards/pull/232#issuecomment-7332890250). The assignment is the local approval reference.
- **Scope / Concern:** The local Selective Pinned Adoption for the standalone `maatify/php-persistence` library at `/`.
- **Supersedes:** [DEC-043](./DEC-043-standards-upgrade-to-028ae94.md)
- **Superseded By:** [DEC-056](./DEC-056-standards-upgrade-to-8e44983.md)
- **Canonical Contract / Current Owner:** [STANDARDS_MANIFEST.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) owns the pin inventory. The pinned [Standards Adoption Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md) owns the adoption mechanism.

## Context

[DEC-043](./DEC-043-standards-upgrade-to-028ae94.md) pinned `028ae948ee1750d7ecb212991dd70049cd42d079`. Standards #232 simplified the release verification proof contract and merged at `14505abd4e3790a02c0e0830aa3bd273ebbc0e70` (tree `57042fbdd061112ff33361fa7a2b019e9ed0dc41`). Release preparation for the next Stable release depends on it. The pinned AI Collaboration Workflow §7.1 forbids a silent upgrade inside an ordinary engineering task, so the upgrade has its own decision.

## Decision

- Pin `Maatify-ltd/php-engineering-standards` at `14505abd4e3790a02c0e0830aa3bd273ebbc0e70` (tree `57042fbdd061112ff33361fa7a2b019e9ed0dc41`), an exact commit and not a floating `main`.
- Keep both activations at `/` with `composer-package` `6.0.0` and `repository-governance` `4.0.0`, and the Standards Adoption Standard `5.0.2`: the three control files are byte-identical at both commits. Keep the same thirteen applicable Standards, with no Additional Standards, Operational Assets, mixed pins or exceptions.
- Two pinned files change: `std-ci-workflow` `10.0.0` to `10.1.0` and `std-testing` `5.0.0` to `5.1.0`. The other fourteen pinned files are byte-identical to the previous pin. All sixteen local files were compared with the upstream blobs at the Adoption Commit, and every relative reference closes within the pinned set except the Profile's structural reference to the excluded External Provider Verification candidate, as before.
- Update the policy snapshot recorded by the PHP security gate to the new Adoption Commit, because a regression test binds it to the Manifest. The pinned PHP Runtime Security Standard blob `f2fb9dad7eae16c0192944abd7b9cd44353490c3` is unchanged, so the floors, the PHP 8.6 official branch evidence and its binding to `std-php-runtime-security 1.0.0` stay as recorded by DEC-043.
- Preserve every continuing contract, [DEC-044](./DEC-044-technical-php-range-for-the-unreleased-candidate.md) and the historical release evidence. No central Decision, test or registry is copied, and no Freeze is claimed.

### Pinned file inventory

Every row was compared with the exact upstream blob at the Adoption Commit.

| Exact upstream path | Previous | Version | Git blob | State |
| --- | ---: | ---: | --- | --- |
| `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md` | `5.0.0` | `5.0.0` | `c1bbc75d7de3c66bc56f1a42ee7b90dbe9366f45` | unchanged |
| `standards/STANDARDS_ADOPTION_STANDARD_AR.md` | `5.0.2` | `5.0.2` | `2d9849361ff3b99561b7cb4cb40e11e70dd2e190` | unchanged |
| `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md` | `13.0.0` | `13.0.0` | `18ead6a9b173133eb9c3aee6d11b1e6b117180ca` | unchanged |
| `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` | `1.0.0` | `1.0.0` | `1f6b977dc308e369d5bc8ee93a37a5553e35d10d` | unchanged |
| `standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md` | `1.0.0` | `1.0.0` | `2c21ee8b3611eb234641bb3c9640ee3ccc756e5f` | unchanged |
| `standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` | `3.1.1` | `3.1.1` | `fa7a2758dcee6748fe4ab10a8b69ef177053c885` | unchanged |
| `standards/packages/CI_WORKFLOW_STANDARD.md` | `10.0.0` | `10.1.0` | `10b3cecb01346db9de9a584bd4bf0e0e1b7feb37` | changed |
| `standards/packages/COMPOSER_PACKAGE_STANDARD.md` | `10.0.0` | `10.0.0` | `b8c31c1d1d7d00807c9c00758bbdd184fd00b46d` | unchanged |
| `standards/packages/LIBRARY_PRESENTATION_STANDARD.md` | `7.0.1` | `7.0.1` | `83a25ab15baab1acc2e52a2f773c0a5ca2faf712` | unchanged |
| `standards/packages/PACKAGE_BUILDING_STANDARD.md` | `7.1.1` | `7.1.1` | `eddce7b0f0e6a0ad49f7409df30729c48b6afaa0` | unchanged |
| `standards/php/PHP_CODING_STYLE_STANDARD.md` | `1.0.3` | `1.0.3` | `1f3581b9e98ee336fac01847a86f71d094db97f9` | unchanged |
| `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md` | `1.0.0` | `1.0.0` | `f2fb9dad7eae16c0192944abd7b9cd44353490c3` | unchanged |
| `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md` | `1.0.0` | `1.0.0` | `92864c0a696af4b571bb9ba8fdd527be9d076d33` | unchanged |
| `standards/profiles/COMPOSER_PACKAGE_PROFILE.md` | `6.0.0` | `6.0.0` | `a27f022377be1af43bd531bd69fca588546744b7` | unchanged |
| `standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md` | `4.0.0` | `4.0.0` | `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed` | unchanged |
| `standards/testing/TESTING_STANDARD.md` | `5.0.0` | `5.1.0` | `55f69fa37508d23556b61a046eb6decac6609cd4` | changed |

## Rationale

Pinning the merged snapshot lets release verification follow the simplified contract that the pinned Standards now state, without re-deciding any design, and keeps the pin exact and reproducible and limited to the rules applicable to this library.

## Consequences

- The previous adoptions and their blob identities remain historical evidence under DEC-043, DEC-042, DEC-029 and DEC-003. Dated conformance evidence under `tests/evidence/` keeps the pin it was produced for.
- Before Release Qualification, Owner Release Authorization and Publication of the next release, the pin is reconciled against the exact current approved policy snapshot ([PHP Runtime Security §4](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#4-security-policy-freshness--evidence-binding)). This upgrade does not itself qualify a release.
- This decision carries no merge, release, consumer adoption or HOLD-lift authority.
