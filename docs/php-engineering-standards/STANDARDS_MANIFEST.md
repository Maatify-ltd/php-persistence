# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `8e44983ec6bdb63f53769f79ce137a1c530cad61`
- **Adoption Date:** `2026-12-20`
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None
- **Mixed-Commit Adoption:** No
- **Operational Assets:** Eleven Skills, their eleven Claude adapters and the governance helper, all pinned at the Adoption Commit and listed under `Pinned Operational Assets Set`.

## Pinned Adoption Control Set

All files below match the exact Adoption Commit byte for byte.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.1.0`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `6.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `6.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Resolved Applicable Standards Set

| Standard ID | Version | Local path | Resolution provenance |
| --- | ---: | --- | --- |
| `std-package-building` | `7.2.1` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | `composer-package @ /`. Standalone reusable Composer library with direct-PDO persistence behavior. |
| `std-composer-package` | `11.0.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | `composer-package @ /`. Standalone Composer library and root package manifest. |
| `std-ci-workflow` | `10.2.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | `composer-package @ /`. Artifact CI verifies the reusable package. |
| `std-php-runtime-security` | `1.0.0` | [PHP_RUNTIME_SECURITY_STANDARD.md](standards/php/PHP_RUNTIME_SECURITY_STANDARD.md) | `composer-package @ /`. The package owns automated CI and release qualification of a standalone reusable Composer library. |
| `std-library-presentation` | `7.1.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | `composer-package @ /`. Standalone library presentation and distribution. |
| `std-testing` | `5.2.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | `composer-package @ /`. Package-owned verification, including repository-provisioned database integration. |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | `composer-package @ /`. Repository-owned PHP source. |
| `std-php-coding-style` | `1.1.0` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | `composer-package @ /`. Repository-owned handwritten PHP. |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | both activations. Durable repository documentation and decision records. |
| `std-decision-governance` | `1.1.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | `repository-governance @ /`. Repository decision governance. |
| `std-ai-collaboration-workflow` | `14.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | `repository-governance @ /`. Repository engineering collaboration. |
| `std-github-phase-stack-workflow` | `5.1.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | `repository-governance @ /`. Repository GitHub phase and integration governance. |
| `std-public-contract-evolution` | `1.2.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | both activations. Published Stable public contract on Packagist. |

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
| --- | --- | --- | --- |
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `128884b90d195a1e593d1bea92e78f5686e99af55fea0bd4b89dce5731187697` |
| `skill` | `.agents/skills/maatify-contract-verification/SKILL.md` | `.agents/skills/maatify-contract-verification/SKILL.md` | `6f7b90059b85dbe17f8c69971e55bfa407b4107725aed2a4b45f8a186c14749f` |
| `skill` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `ce45de90a2fa4080d572c4ac4bcc684d3d72040f0c071e71d62473e1d67948e8` |
| `skill` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `138ca28005a1a768b3d6389cf58ed1ee3079f43ff2adb4236eb6db30c2fe88e0` |
| `skill` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `082d32d14b258857070061ec14ac4a38c7d19b94da917c63ee390a9b8e4e322b` |
| `skill` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `b9656a02d8bb5ab50a08fade597ac87d65fca4c1d1e56ede6a8690dc9aa0d8e1` |
| `skill` | `.agents/skills/maatify-package-development/SKILL.md` | `.agents/skills/maatify-package-development/SKILL.md` | `c23d613341d8d209c54e9e55e982866c9c9470e4c3ddf9c5a93bfc644434444e` |
| `skill` | `.agents/skills/maatify-release-publication/SKILL.md` | `.agents/skills/maatify-release-publication/SKILL.md` | `88cb43ec69bbe23dc85f8d7da9a17e7d9a77986e1dbc3d26609d706309d3ce41` |
| `skill` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `f37db0afb3f5bfd6ccdb404084eb7c3042b0607a2e3ba05f642b697ebe85c299` |
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `3d6d2fa486bd1a568e219472d66a3cdfa527d38c23731a51cf5177be115a582c` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `5c14a650bf7babb708faee1206c0f1a57e60f10cefb1b62a370183a0ec6708e7` |
| `skill` | `.agents/skills/maatify-testing-verification/SKILL.md` | `.agents/skills/maatify-testing-verification/SKILL.md` | `0ea05e3527bce426baf31835c792425ae5ff0d72048e3abec4160be333ecbd5d` |
| `provider-adapter` | `.claude/skills/maatify-contract-verification/SKILL.md` | `.claude/skills/maatify-contract-verification/SKILL.md` | `bdb2354340537f972a6b7350adafcea702b3c02135abf1a9c060b454e65f79e5` |
| `provider-adapter` | `.claude/skills/maatify-documentation-verification/SKILL.md` | `.claude/skills/maatify-documentation-verification/SKILL.md` | `cb2a300b75ee1c3b3a4db2bd89de6f8280794d1c2fe5909c8e717ea0beae6217` |
| `provider-adapter` | `.claude/skills/maatify-engineering-execution/SKILL.md` | `.claude/skills/maatify-engineering-execution/SKILL.md` | `5124f1cd18c7f4d7effc51905552ea160e735d222cdea8c8ffc6bbf41e3925d9` |
| `provider-adapter` | `.claude/skills/maatify-impact-analysis/SKILL.md` | `.claude/skills/maatify-impact-analysis/SKILL.md` | `421d0852b5c24edc2e0d0d708a6e3eed789e34812ec53e5e1f241f58b9053801` |
| `provider-adapter` | `.claude/skills/maatify-lead-engineering-review/SKILL.md` | `.claude/skills/maatify-lead-engineering-review/SKILL.md` | `e1eec4ebc40f96d54ff5ca9f4c3580111c3e8e92d166b4fe03939ad440ff1a96` |
| `provider-adapter` | `.claude/skills/maatify-package-development/SKILL.md` | `.claude/skills/maatify-package-development/SKILL.md` | `b7faf76cf0ca329804ad57827e7bc1618a81d6139e86bd02c900c5b20dc8951b` |
| `provider-adapter` | `.claude/skills/maatify-release-publication/SKILL.md` | `.claude/skills/maatify-release-publication/SKILL.md` | `00171c6e755ac4ae47987858dafc7c155a4a0574676230c3db7c17de8c1815f5` |
| `provider-adapter` | `.claude/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.claude/skills/maatify-standards-adoption-upgrade/SKILL.md` | `7bac4536e1f99433df86fb3112134e91bea408229a5537d754f7aaa316910cdf` |
| `provider-adapter` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `.claude/skills/maatify-standards-context-lifecycle/SKILL.md` | `88cd008ffb0ec0d44e4498edd4a1b00b4f2e728c6247e6a3aae44839f051d2cf` |
| `provider-adapter` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `.claude/skills/maatify-strict-release-acceptance/SKILL.md` | `2b305b1215ed21aba83149d199e4f13c0d4859d958f9d9ad4d5b8c6a321d6597` |
| `provider-adapter` | `.claude/skills/maatify-testing-verification/SKILL.md` | `.claude/skills/maatify-testing-verification/SKILL.md` | `738e172f1e28d7a98a4c24b1c1ddada202a453e26af14f2b8d5822f6262ce87a` |

## Resolution Summary

Stage 1 resolved eleven direct candidates for `composer-package @ /` and five for `repository-governance @ /`. Neither Profile extends another. Documentation Lifecycle and Public Contract Evolution are shared, yielding fourteen distinct candidates. All candidate paths and required metadata were verified at the Adoption Commit.

The root is the standalone `maatify/php-persistence` library, with its own [Composer manifest](../../composer.json), PHP source, database integration tests, and release-facing documentation. The [published Stable `1.0.0`](https://packagist.org/packages/maatify/php-persistence#v1.0.0) exposes a supported public contract, so Public Contract Evolution applies under both activations. The repository-provisioned MySQL and MariaDB integration services do not make this artifact the owner of an externally controlled provider-specific contract. External Provider Verification §1 excludes that candidate. The `composer-package` Profile retains its structural reference to it for Stage 1. PHP Runtime Security §1 applies the Standard to a Scope that owns automated CI or release qualification of a standalone reusable Composer package, which this root does; the library has no Deployable Project Host runtime, so its §3 obligations do not attach to this Scope.

The applicable union contains thirteen Standards. All relative file references from those Standards close within the final Pinned Sets, except the Profile's structural reference to the excluded External Provider Verification candidate. No additional Standards or mixed pins are used.

The Operational Assets are not Standards and do not enter either stage. Each file is read from the exact Adoption Commit at the same path, with the SHA-256 of its raw content, and each adapter under `.claude/skills/` opens the Skill of the same name under `.agents/skills/`. The eleven Skills fit a standalone Composer library and its release; every required Skill they name is pinned, and each canonical reference they declare resolves to a pinned Standard. Their conditional references to the Standard Versioning Policy and to the excluded External Provider Verification candidate stay unpinned, which the pinned Skills allow. The Skills for Host modules, Independent Bases and external provider contracts are not adopted, because this root is none of those.

**Upgrade from `14505abd4e3790a02c0e0830aa3bd273ebbc0e70` (the previous pin on `main`).** The two Profiles are byte-identical at both commits, so Stage 1 yields the same fourteen candidates and Stage 2 the same thirteen applicable Standards; External Provider Verification §1 still excludes this root. Of the sixteen pinned files, five are byte-identical and eleven changed, each under a new version: `std-standards-adoption` `5.1.0`, `std-ai-collaboration-workflow` `14.0.0`, `std-github-phase-stack-workflow` `5.1.0`, `std-public-contract-evolution` `1.2.0`, `std-decision-governance` `1.1.0`, `std-ci-workflow` `10.2.0`, `std-composer-package` `11.0.0`, `std-library-presentation` `7.1.0`, `std-package-building` `7.2.1`, `std-php-coding-style` `1.1.0` and `std-testing` `5.2.0`. No pinned version was reused for different content. The Adoption Commit is the last central `main` commit with a passing governance check; the later `a35f03d4e6027fd7639561a9cba11468df1e6b74` changes only a workflow file and has the same standards and assets. The upgrade also adopts Operational Assets for the first time.

The full inventory, the authorization and the local alignment are recorded in [DEC-056](../decisions/DEC-056-standards-upgrade-to-8e44983.md), which supersedes [DEC-046](../decisions/DEC-046-standards-upgrade-to-14505ab.md).
