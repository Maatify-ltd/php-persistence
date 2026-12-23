# DEC-056 — Selective pinned standards upgrade to 8e44983

- **Decision ID:** `DEC-056`
- **Title:** Selective pinned standards upgrade to 8e44983
- **Status:** `SUPERSEDED`
- **Date:** `2026-12-20`
- **Decision Authority:** The Project Owner directed this upgrade on 2026-12-20, together with the adoption of Operational Assets and the archive alignment that Composer Package Standard `11.0.0` requires, in the same change. The direction is recorded on [pull request #150](https://github.com/Maatify-ltd/php-persistence/pull/150), which carries this record.
- **Scope / Concern:** The local Selective Pinned Adoption for the standalone `maatify/php-persistence` library at `/`, its first Operational Assets, and the package archive contents that the newly pinned Composer Package Standard governs.
- **Supersedes:** [DEC-046](./DEC-046-standards-upgrade-to-14505ab.md)
- **Superseded By:** [DEC-057](./DEC-057-standards-upgrade-to-00b71f0.md)
- **Canonical Contract / Current Owner:** [STANDARDS_MANIFEST.md](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) owns the pin and asset inventory. The pinned [Standards Adoption Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/STANDARDS_ADOPTION_STANDARD_AR.md) owns the adoption mechanism. The pinned [Composer Package Standard](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md) §26 owns the archive rule.

## Context

[DEC-046](./DEC-046-standards-upgrade-to-14505ab.md) pinned `14505abd4e3790a02c0e0830aa3bd273ebbc0e70`. Central `main` has since changed eleven of the sixteen pinned files and published Operational Skills with a governance helper. The latest central commit, `a35f03d4e6027fd7639561a9cba11468df1e6b74`, failed its governance check because the CI host could not resolve the commit; it changes only a workflow file. Its parent `8e44983ec6bdb63f53769f79ce137a1c530cad61` passed the same check and has identical standards and assets. The pinned AI Collaboration Workflow §7.1 forbids a silent upgrade inside an ordinary task, so the upgrade has its own decision.

## Decision

- Pin `Maatify-ltd/php-engineering-standards` at `8e44983ec6bdb63f53769f79ce137a1c530cad61` (tree `732c22f1149eb0ec8679d4fbe73e4a15d8cfc1ad`), an exact commit and not a floating `main`.
- Keep both activations at `/` with `composer-package` `6.0.0` and `repository-governance` `4.0.0`: both Profiles are byte-identical at both commits. Stage 1 yields the same fourteen candidates and Stage 2 the same thirteen applicable Standards. External Provider Verification §1 still excludes this root. No Additional Standards, mixed pins or exceptions.
- Eleven pinned files change, each under a new version; five are byte-identical. Every changed file carries a version different from its previous pin, so no frozen version is reused for other content. All sixteen local files equal the upstream blobs at the Adoption Commit, and every relative reference closes within the pinned set except the Profile's structural reference to the excluded External Provider Verification candidate and illustrative links inside code examples, as before.
- Adopt Operational Assets for the first time: eleven Skills that fit a standalone Composer library and its release, the Claude adapter of each, and the deterministic governance helper, all at the Adoption Commit. Each canonical reference of these Skills resolves to a pinned Standard and each required Skill is pinned. The Skills for Host modules, Independent Bases and external provider contracts are not adopted. The helper reports `mechanical_status: VALID` in `reconciliation` mode and in `manifest-validation` mode against the exact Adoption Commit; that is a mechanical result, not this review.
- Align the package archive with Composer Package Standard `11.0.0` §26: `AGENTS.md`, `.agents/`, `.claude/` and `docs/php-engineering-standards/` are `export-ignore`, and Release Artifact Verification rejects `AGENTS.md` and `docs/php-engineering-standards/` in either archive. Relative links from shipped documentation to those paths become absolute links to the same paths on `main`, so no shipped link breaks. Required files and consumer documentation are unchanged.
- Keep the pinned assets byte-identical: the style tooling skips `.agents/`. Update the policy snapshot recorded by the PHP security gate to the new Adoption Commit; the PHP Runtime Security Standard blob is unchanged. Reconcile `AGENTS.md` with AI Collaboration Workflow `14.0.0` §1.2.
- Preserve every continuing contract, [DEC-044](./DEC-044-technical-php-range-for-the-unreleased-candidate.md) and the historical release evidence. No central Decision or test is copied, and no Freeze is claimed.

### Pinned file inventory

Every row was compared with the exact upstream blob at the Adoption Commit.

| Exact upstream path | Previous | Version | Git blob | State |
| --- | ---: | ---: | --- | --- |
| `standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md` | `5.0.0` | `5.1.0` | `d7de971d042630af7c21e35a53581819050fc727` | changed |
| `standards/STANDARDS_ADOPTION_STANDARD_AR.md` | `5.0.2` | `5.1.0` | `4352c3e12cc0d1249e114ce18d3a07ec78eb3e0e` | changed |
| `standards/ai/AI_COLLABORATION_WORKFLOW_AR.md` | `13.0.0` | `14.0.0` | `b4c5e52ecedb7f1644054f45052eb98faca1afac` | changed |
| `standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md` | `1.0.0` | `1.2.0` | `681950fe4251f4c55efa512e10c91812fd450c9c` | changed |
| `standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md` | `1.0.0` | `1.1.0` | `0288b2c78892f293da008f241637d96867305d4d` | changed |
| `standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md` | `3.1.1` | `3.1.1` | `fa7a2758dcee6748fe4ab10a8b69ef177053c885` | unchanged |
| `standards/packages/CI_WORKFLOW_STANDARD.md` | `10.1.0` | `10.2.0` | `d620065fc40c426666958816591881345821ef95` | changed |
| `standards/packages/COMPOSER_PACKAGE_STANDARD.md` | `10.0.0` | `11.0.0` | `08265c4ee9fa240e5111e6418727241a0dc3fdc5` | changed |
| `standards/packages/LIBRARY_PRESENTATION_STANDARD.md` | `7.0.1` | `7.1.0` | `58a9fe9e9f2550f799dbbefcfecbb96110512b95` | changed |
| `standards/packages/PACKAGE_BUILDING_STANDARD.md` | `7.1.1` | `7.2.1` | `769d7776860813996a4195d96f2de42f8fc57811` | changed |
| `standards/php/PHP_CODING_STYLE_STANDARD.md` | `1.0.3` | `1.1.0` | `e4b32046b705f9758c19f5d889fa46a328de007f` | changed |
| `standards/php/PHP_RUNTIME_SECURITY_STANDARD.md` | `1.0.0` | `1.0.0` | `f2fb9dad7eae16c0192944abd7b9cd44353490c3` | unchanged |
| `standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md` | `1.0.0` | `1.0.0` | `92864c0a696af4b571bb9ba8fdd527be9d076d33` | unchanged |
| `standards/profiles/COMPOSER_PACKAGE_PROFILE.md` | `6.0.0` | `6.0.0` | `a27f022377be1af43bd531bd69fca588546744b7` | unchanged |
| `standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md` | `4.0.0` | `4.0.0` | `4ec0c4513b9c49480996bc9e6e0bb48d9639f4ed` | unchanged |
| `standards/testing/TESTING_STANDARD.md` | `5.1.0` | `5.2.0` | `7f3b0b3422c4adba258c0ddd8caf26e0a1a94422` | changed |

The Operational Assets, with their SHA-256, are listed in the Manifest.

## Rationale

The pinned Standards now carry simpler adoption, workflow and coding-style contracts and an explicit archive rule for governance assets. Pinning them, with the Skills that route that work, keeps the pin exact and reproducible and limited to rules applicable to this library. Excluding the governance assets keeps the archive to what consumers need, as the pinned Composer Package Standard requires.

## Consequences

- The previous adoptions and their blob identities remain historical evidence under DEC-046, DEC-043, DEC-042, DEC-029 and DEC-003. Dated conformance evidence under `tests/evidence/` keeps the pin it was produced for.
- The published `1.0.0`, `1.1.0` and `1.2.0` archives are immutable and still contain `AGENTS.md` and the pinned Standards of their time; only future archives change.
- Before Release Qualification, Owner Release Authorization and Publication of the next release, the pin is reconciled against the exact current approved policy snapshot ([PHP Runtime Security §4](https://github.com/Maatify-ltd/php-persistence/blob/0547ab3f3e157d69ef8c26690e0629796b432e2e/docs/php-engineering-standards/standards/php/PHP_RUNTIME_SECURITY_STANDARD.md#4-security-policy-freshness--evidence-binding)). This upgrade does not itself qualify a release.
- This decision carries no merge, release, consumer adoption or HOLD-lift authority.
