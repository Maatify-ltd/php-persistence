# Release Artifact Verification

## Verify the Stable 1.0.0 target

[`maatify/php-persistence:1.0.0`](https://packagist.org/packages/maatify/php-persistence#v1.0.0) was published from the qualified commit tagged [`v1.0.0`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0). This is a historical archive check. Run it from the root of a current checkout of this repository, with Git, tar, PHP, and Composer available. Clone the tag into a separate clean directory, then run the tagged verifier through the reference guard:

```sh
QUALIFIED_SHA=c6aeab8863aa34a43387d0698c42e50841cfa263
git clone --quiet --branch v1.0.0 https://github.com/Maatify-ltd/php-persistence.git published-1.0.0
bash scripts/historical-release-guard.sh --checkout=published-1.0.0 --ref=refs/tags/v1.0.0 --sha="$QUALIFIED_SHA" \
  -- composer release:verify -- --target=1.0.0 --sha="$QUALIFIED_SHA"
```

`QUALIFIED_SHA` is the independently recorded qualified commit, not a tag lookup. Before it runs the verifier, the guard fails if the tag is missing or resolves to another commit, if the checkout is not at that commit, or if the checkout has local changes, extra or ignored files, or any file whose bytes or executable mode differ from the qualified tree. Git object replacement is disabled for these checks. The verifier itself is the one from the tag, unchanged.

The verifier accepts only the exact `1.0.0` target and a full commit SHA. It checks the selected commit in an isolated checkout and produces independent Git and Composer archives. For each archive it checks required consumer files and examples, the full runtime source, exclusions for repository-only and sensitive paths, and byte equality against the selected commit. The verifier checks Composer identity and production PSR-4 autoloading, exact target and installation markers in the README, the undated CHANGELOG target heading, and the SECURITY lifecycle and support markers. The output records package target, commit, tree, sorted file inventories, SHA-256 hashes, and the verification result. The temporary workspace is removed when verification ends.

Structural checks cover archive paths and private key markers. The release review verifies claims and their context, the allocation of CHANGELOG entries and any remaining unreleased changes, support semantics, local links, and archive contents for sensitive data.

The required CI job sets up PHP with the current security floors from the current checkout, checks out `v1.0.0` into `published-1.0.0`, and runs the same guard and tagged verifier. For a future release, run Release Artifact Verification for the new exact target on its actual `main` candidate SHA.

## Verify the historical RC.2 archive

[`maatify/php-persistence:1.0.0-rc.2`](https://packagist.org/packages/maatify/php-persistence#v1.0.0-rc.2) was published from the qualified commit tagged [`v1.0.0-rc.2`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0-rc.2). The CI job verifies this target separately with the verifier from that tag. Run the same historical check from the root of a current checkout:

```sh
QUALIFIED_SHA=71dc61548e48fd053376db69149a00bc87069b70
git clone --quiet --branch v1.0.0-rc.2 https://github.com/Maatify-ltd/php-persistence.git published-rc2
bash scripts/historical-release-guard.sh --checkout=published-rc2 --ref=refs/tags/v1.0.0-rc.2 --sha="$QUALIFIED_SHA" \
  -- composer release:verify -- --target=1.0.0-rc.2 --sha="$QUALIFIED_SHA"
```

## Verify a new target on its candidate commit

The two historical checks above run the verifier that was tagged with each published release. A new exact target `X` is verified with the current verifier, from a checkout of the candidate `main` commit, on that same commit:

```sh
composer release:verify -- --target=X --sha=<candidate SHA> [--mechanical-only] \
  [--qualification-state=<file>] [--acceptance=<file>]...
```

The target is an exact SemVer, never a range or a tag name. The command builds the `git archive` and the `composer archive` of that commit. The release presentation obligations and their minimum proof modes are declared in the verifier itself (`scripts/release-verification.php`): the manifest, the required files and runtime source in both archives (`RP-FILES`), byte equality of both archives with the commit and the allowed paths (`RP-DIST`), the required lines derived from the exact target (the identity line, the install command and its conditional-resolution sentence, the SECURITY lifecycle line), and the CHANGELOG carrier line, which is the first release heading after `## [Unreleased]`. Lines are compared by bytes, each must appear once, and every other heading or claim is judged by the Lead's review, not by a parser.

- `--mechanical-only` records the mechanical components alone (`RAV MECHANICAL-ONLY PASS|FAIL`, exit status 0 or 1). It reads no semantic verdict and records none. CI runs it on the candidate commit for the declared target as a mechanical check only.
- Without it, the command also binds a recorded Lead acceptance. The Lead's review and verdicts live in the GitHub record. The `--acceptance` entry is a small JSON document that names the package, target, full SHA and tree, the raw hash of each review file in both archives, the qualification state (`--qualification-state` supplies the independent one), the reference to the Lead's record, that record's SHA-256, and a `PASS` or `FAIL` verdict with a location for each semantic obligation. Exactly one entry must claim the candidate: none, several or an unreadable entry is ambiguity, and a `FAIL` verdict is never replaced by another entry. The verifier proves that the entry names this candidate and is complete. It does not perform, authenticate or replace the Lead's review.
- The result is `FAIL` (exit status 1), `NOT QUALIFIED` (exit status 4) or `RAV PASS` (exit status 0). A mechanical `FAIL`, a missing component or an unevaluated one is always `FAIL`, whatever the acceptance says. Without a complete bound acceptance the result is `NOT QUALIFIED`. A conditional or partial pass does not exist.
- `RAV EVIDENCE` prints the target, SHA, tree, both archive hashes, the raw hash of every file of each archive, the Lead record reference and hash, and the result. Retain that line outside the candidate tree together with its own SHA-256. Published Artifact Verification consumes it.

The regression suite covers these results with test-owned specimens that do not read live release documentation, the network or a local tag: `tests/Regression/ReleaseVerificationTest.php` for the mechanical components, the acceptance binding and the gate decision, and `tests/Regression/ReleaseArtifactCliTest.php` for the command on a temporary repository. A bound acceptance built by a test is a specimen of the binding checks and never a real review.

## Release evidence handoff

For first-Stable eligibility, follow [Library Presentation Standard §14.1](../php-engineering-standards/standards/packages/LIBRARY_PRESENTATION_STANDARD.md#141-first-stable-release-gate). When using an exception, obtain Owner approval and an indexed `ACTIVE` decision before qualification. Include an immutable reference to that decision alongside the candidate SHA.

Before requesting publication authorization, record `maatify/php-persistence`, the exact target version, and the actual `main` candidate SHA. Attach separate passing results for [Full Applicable CI](../php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#24-release-sha-qualification), the [Consumer Verification Harness](CONSUMER_VERIFICATION.md), and [Release Artifact Verification](../php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#25-release-artifact-verification) for that candidate, along with Strict Lead Acceptance. After external publication, attach [Published Artifact Verification](../php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#26-published-artifact-verification) for the published target and qualified SHA.

## Published Artifact Verification

For a new target, run the verifier of the candidate commit with the retained qualification evidence: `composer release:verify-published -- --target=X --sha=<qualified SHA> --evidence=<RAV evidence file> --evidence-sha256=<hash retained for that file>`. The evidence file must match its retained hash and bind the package, target, SHA and tree to a `RAV PASS` that names the Lead acceptance record and its hash. The qualified `git archive` must match the raw file hashes it retains, and the installed distribution must match the retained hashes of the qualified composer archive. The semantic review is not repeated and live `main` is not consulted. The historical commands below run the verifier that was tagged with each release.

To verify the published Stable `1.0.0` distribution, run this command inside the separate `published-1.0.0` checkout created above, with the same `QUALIFIED_SHA`.

```sh
composer release:verify-published -- --target=1.0.0 --sha="$QUALIFIED_SHA"
```

The verifier requires the local release tag to resolve to that SHA. It uses a fresh external Composer project, home, and cache, with scripts and plugins disabled. It checks the resolved Packagist version and both GitHub references, then requires Composer's installed metadata to report `dist` at the expected package path. It checks required files, runtime paths, and release presentation, and compares the complete installed inventory and file bytes with a Git archive of the qualified commit. Missing metadata or files, source fallback, and content differences fail verification.

Save the output and exit status with the release evidence. The verifier records the expected target and Composer configuration separately from the resolution and installed metadata it observes. Those records remain available when a check fails, including when a failed Composer update leaves installed metadata. The content record includes file hashes and differences found during comparison. It hashes unexpected paths and redacts values outside the allowed metadata formats. The final `PAV RESULT` records integrity, the failure stage where applicable, and the cleanup result.

The Consumer Verification Harness supplies separate runtime evidence. Publication State is established by separate external availability evidence. If that evidence still shows the version is available after an integrity failure, it remains Published with integrity `NOT PASS`. If the failure supplies credible evidence that the version no longer resolves or installs, re-verify Publication State and record `RE-VERIFY` while that check is pending. See [CI Workflow Standard §2.6](../php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#26-published-artifact-verification).

### Historical RC.2 publication check

For the earlier release, run its original verifier from a separate checkout at `v1.0.0-rc.2`.

```sh
QUALIFIED_SHA=71dc61548e48fd053376db69149a00bc87069b70
composer release:verify-published -- --target=1.0.0-rc.2 --sha="$QUALIFIED_SHA"
```
