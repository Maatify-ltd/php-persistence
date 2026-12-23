# DEC-043 — Selective pinned standards upgrade to 028ae94

- **Decision ID:** `DEC-043`
- **Title:** Selective pinned standards upgrade to 028ae94
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-01`
- **Decision Authority:** The Project Owner authorized this local upgrade explicitly on 2026-12-01, [recorded in Issue #126](https://github.com/Maatify-ltd/php-persistence/issues/126#issuecomment-7300435748). The central Owner design approval and version identities are recorded in [Standards #229](https://github.com/Maatify-ltd/php-engineering-standards/issues/229#issuecomment-7295467573), and the central merge in its [post-merge reconciliation](https://github.com/Maatify-ltd/php-engineering-standards/issues/229#issuecomment-7298454118).
- **Scope / Concern:** The local Selective Pinned Adoption for the standalone `maatify/php-persistence` library at `/`, and the local CI contract that the newly pinned Standards change.
- **Supersedes:** [DEC-042](./DEC-042-standards-upgrade-to-18dec6d.md)
- **Superseded By:** [DEC-046](./DEC-046-standards-upgrade-to-14505ab.md)
- **Canonical Contract / Current Owner:** [STANDARDS_MANIFEST.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) owns the pin inventory. The pinned [Standards Adoption Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md) owns the adoption mechanism. The pinned [PHP Runtime Security Standard](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) owns the PHP security patch floors.

## Context

[DEC-042](./DEC-042-standards-upgrade-to-18dec6d.md) proposed `18dec6dd08b9dfb46cc51873b70e66a61d6541b5` in this pull request; it was never merged, and `main` stayed pinned at `c1dbb2da062a35c45638abf2bcb2ae210140eb5d`. That candidate's Composer Package Standard `9.0.0` coupled a library's `require.php` to central PHP security patch floors. The Technical Lead review of that upgrade held the pull request because a library cannot follow each upstream security release through its public constraint. [Standards #229](https://github.com/Maatify-ltd/php-engineering-standards/issues/229) separated the three contracts, and [Standards #230](https://github.com/Maatify-ltd/php-engineering-standards/pull/230) merged as `028ae948ee1750d7ecb212991dd70049cd42d079` (tree `a2d224fcbd88e236d1e0eeceb1cb9ffd3de491d1`, sole parent `18dec6d`). It moves the canonical floors to a new PHP Runtime Security Standard, makes `require.php` and `config.platform.php` express technical compatibility only, and changes the CI security gate and dependency-resolution rules. The pinned AI Collaboration Workflow §7.1 forbids a silent upgrade inside an ordinary engineering task, so this upgrade has its own Owner authorization.

## Decision

- Pin `Maatify-ltd/php-engineering-standards` at `028ae948ee1750d7ecb212991dd70049cd42d079` (tree `a2d224fcbd88e236d1e0eeceb1cb9ffd3de491d1`). Both activations stay at `/`: `composer-package` moves from `5.0.0` to `6.0.0`, which adds the PHP Runtime Security Standard as a direct candidate, and `repository-governance` stays at `4.0.0`.
- Resolve thirteen applicable Standards: the previous twelve plus `std-php-runtime-security`. It applies because this root owns automated CI and release qualification of a standalone reusable Composer package ([PHP Runtime Security §1](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#1-applicability)). The library has no Deployable Project Host runtime, so §3 of that Standard does not attach to this Scope. External Provider Verification remains outside the set by its canonical applicability.
- Adopt with no Additional Standards, Operational Assets, mixed pins, or exceptions. The earlier request for a local PHP-floor exception is not needed and is not adopted: the central policy now owns the separation, so no local waiver exists.
- Keep the published `v1.0.0` Composer constraint as published: `require.php` `>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0` and `config.platform.php` `8.4.27` stay in that immutable artifact ([Composer Package §15.1](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md#151-php-constraint)), and raising a central floor never requires a constraint change. The Owner later directed a purely technical range for the unreleased candidate, recorded in [DEC-044](./DEC-044-technical-php-range-for-the-unreleased-candidate.md), which supersedes this retention only for that candidate.
- Align the local CI with CI Workflow `10.0.0`:
  - The interpreter gate reads its floors from PHP Runtime Security §2, records the policy snapshot and outcome in the job output, and fails closed on an unknown or end-of-life minor.
  - PHP 8.6, which has no numeric floor, passes only on recorded official branch evidence (below).
  - The latest-compatible graph resolves against the effective actual platform, and the lowest graph against the declared technical minimum, through one script, with the static and test verification on both graphs.
  - The Composer boundary check verifies the declared range as a technical boundary, without asserting a security floor.
- Reconcile the historical archive guard's fixture naming noted by the Technical Lead: the test case that printed the complete listing and then failed is named for what it does, and its environment flag says the same.

### PHP 8.6 official branch evidence

[CI Workflow §7.1](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#71-php-security-patch-floor-verification) requires, for a Stable minor without a canonical floor, that every qualifying lane verifies the actual patch against official branch-specific security evidence before package checks, and that a higher version number alone does not establish coverage of earlier fixes. The evidence recorded for PHP 8.6 on 2026-12-01 was checked as follows:

- `https://www.php.net/releases/index.php?json&version=8.6` reports `8.6.0` as the released version of the branch, dated 19 November 2026, and lists `8.6` among the supported versions.
- The `8.6.0` section of `https://www.php.net/ChangeLog-8.php` lists every one of the 35 GitHub security advisories and CVE identifiers fixed in `8.5.13` and every one of the 28 fixed in `8.4.28`, so the branch does not predate the security release that created those floors. No `8.6` patch release exists yet.
- The `php/php-src` published security advisories (queried through the GitHub API on 2026-12-01) list none whose vulnerable range names `8.6`, and the latest was published on 2026-11-19.

The record in `php-security-evidence.tsv` therefore covers `8.6.0` and later patches. It is bound to `std-php-runtime-security 1.0.0`. It is not a canonical floor and never overrides one. A later advisory or `8.6` release, or a policy revision, requires re-verification before the record is trusted.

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
| `standards/packages/CI_WORKFLOW_STANDARD.md` | `9.0.0` | `10.0.0` | `52ffc7124f6f0244e0ca7f2e64d7781ac84ab78a` | changed |
| `standards/packages/COMPOSER_PACKAGE_STANDARD.md` | `9.0.0` | `10.0.0` | `b8c31c1d1d7d00807c9c00758bbdd184fd00b46d` | changed |
| `standards/packages/LIBRARY_PRESENTATION_STANDARD.md` | `7.0.1` | `7.0.1` | `83a25ab15baab1acc2e52a2f773c0a5ca2faf712` | unchanged |
| `standards/packages/PACKAGE_BUILDING_STANDARD.md` | `7.1.0` | `7.1.1` | `eddce7b0f0e6a0ad49f7409df30729c48b6afaa0` | changed |
| `standards/php/PHP_CODING_STYLE_STANDARD.md` | `1.0.3` | `1.0.3` | `1f3581b9e98ee336fac01847a86f71d094db97f9` | unchanged |
| `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md` | `—` | `1.0.0` | `f2fb9dad7eae16c0192944abd7b9cd44353490c3` | added |
| `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md` | `1.0.0` | `1.0.0` | `92864c0a696af4b571bb9ba8fdd527be9d076d33` | unchanged |
| `standards/profiles/COMPOSER_PACKAGE_PROFILE.md` | `5.0.0` | `6.0.0` | `a27f022377be1af43bd531bd69fca588546744b7` | changed |
| `standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md` | `4.0.0` | `4.0.0` | `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed` | unchanged |
| `standards/testing/TESTING_STANDARD.md` | `5.0.0` | `5.0.0` | `f2ab8669841fccbbc2bc05c7eb9a077dee0d2120` | unchanged |

## Rationale

Pinning the merged snapshot closes the policy question that held the previous upgrade without weakening any floor: the CI still fails closed on the interpreter, and the library no longer has to rewrite a published public constraint for each upstream security release. Resolving the changed Profile against this exact commit keeps the pin reproducible and limited to the rules applicable to this library.

## Consequences

- The previous adoptions and their blob identities remain historical evidence under DEC-042, DEC-029 and DEC-003. Dated conformance evidence under `tests/evidence/` keeps the pin it was produced for.
- The central record claims no consumer migration and no new Freeze event for the changed versions, and this adoption does not assert one. The Owner treats the earlier blobs of the changed Standards as used, and none of them is pinned here.
- Before Release Qualification, Owner Release Authorization and Publication of the next release, the pin is reconciled against the exact current approved policy snapshot, and qualification is re-evaluated if the canonical policy changes before Publication ([PHP Runtime Security §4](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#4-security-policy-freshness--evidence-binding)). This upgrade does not itself qualify a release.
- The release presentation proof contract and the reviewer-designation Decision Record stay separate work with their own Owner decisions, as DEC-042 recorded.
- The Owner decided the candidate's purely technical range in [DEC-044](./DEC-044-technical-php-range-for-the-unreleased-candidate.md). This decision changes no published compatibility.
- This decision carries no merge, release, consumer adoption or HOLD-lift authority.
