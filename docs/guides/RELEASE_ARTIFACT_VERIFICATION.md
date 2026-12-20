# Release Artifact Verification

## Verify the Stable 1.2.0 target

[`maatify/php-persistence:1.2.0`](https://packagist.org/packages/maatify/php-persistence#v1.2.0) was published from the qualified commit tagged [`v1.2.0`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.2.0) on 2026-12-11. This is a historical, **mechanical** archive check: it runs the verifier that was tagged with the release and proves the mechanical components for that commit. The full RAV for `1.2.0`, with the Lead's semantic acceptance, is recorded on the release thread ([#132](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7610999806)) with the retained evidence; this command does not reproduce it. From the root of a current checkout:

```sh
git clone --quiet --branch v1.2.0 https://github.com/Maatify-ltd/php-persistence.git published-1.2.0
bash scripts/historical-release-guard.sh --checkout=published-1.2.0 --ref=refs/tags/v1.2.0 --sha=2b8c10cd4d969d104c424d87b6f5a9cb4425285c \
  -- composer release:verify -- --target=1.2.0 --sha=2b8c10cd4d969d104c424d87b6f5a9cb4425285c
```

The SHA in the command is the independently recorded qualified commit, as for the earlier targets, and the same guard runs before the tagged verifier. The required CI job runs this check in a separate checkout of `v1.2.0` next to the three checks below. The moving `main` is not checked against an earlier target: its documents describe the current state and may differ from the qualified artifact.

## Verify the Stable 1.1.0 target

[`maatify/php-persistence:1.1.0`](https://packagist.org/packages/maatify/php-persistence#v1.1.0) was published from the qualified commit tagged [`v1.1.0`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.1.0) on 2026-12-02. This is a historical, **mechanical** archive check: it runs the verifier that was tagged with the release and proves the mechanical components for that commit. The full RAV for `1.1.0`, with the Lead's semantic acceptance, is recorded on the release thread ([#129](https://github.com/Maatify-ltd/php-persistence/issues/129)) with the retained evidence; this command does not reproduce it. From the root of a current checkout:

```sh
git clone --quiet --branch v1.1.0 https://github.com/Maatify-ltd/php-persistence.git published-1.1.0
bash scripts/historical-release-guard.sh --checkout=published-1.1.0 --ref=refs/tags/v1.1.0 --sha=41bf988a10af522168de18a835947309b03b8376 \
  -- composer release:verify -- --target=1.1.0 --sha=41bf988a10af522168de18a835947309b03b8376
```

The SHA in the command is the independently recorded qualified commit, as for the earlier targets, and the same guard runs before the tagged verifier. The required CI job runs this check in a separate checkout of `v1.1.0` next to the other historical checks. The moving `main` is not checked against an earlier target: its documents describe the current state and differ from the undated qualified artifact.

## Verify the Stable 1.0.0 target

[`maatify/php-persistence:1.0.0`](https://packagist.org/packages/maatify/php-persistence#v1.0.0) was published from the qualified commit tagged [`v1.0.0`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0). This is a historical archive check. Run it from the root of a current checkout of this repository, with Git, tar, PHP, and Composer available. Clone the tag into a separate clean directory, then run the tagged verifier through the reference guard:

```sh
git clone --quiet --branch v1.0.0 https://github.com/Maatify-ltd/php-persistence.git published-1.0.0
bash scripts/historical-release-guard.sh --checkout=published-1.0.0 --ref=refs/tags/v1.0.0 --sha=c6aeab8863aa34a43387d0698c42e50841cfa263 \
  -- composer release:verify -- --target=1.0.0 --sha=c6aeab8863aa34a43387d0698c42e50841cfa263
```

The SHA in the command is the independently recorded qualified commit, not a tag lookup. Before it runs the verifier, the guard fails if the tag is missing or resolves to another commit, if the checkout is not at that commit, or if the checkout has local changes, extra or ignored files, or any file whose bytes or executable mode differ from the qualified tree. Git object replacement is disabled for these checks. The verifier itself is the one from the tag, unchanged.

The verifier accepts only the exact `1.0.0` target and a full commit SHA. It checks the selected commit in an isolated checkout and produces independent Git and Composer archives. For each archive it checks required consumer files and examples, the full runtime source, exclusions for repository-only and sensitive paths, and byte equality against the selected commit. The verifier checks Composer identity and production PSR-4 autoloading, exact target and installation markers in the README, the undated CHANGELOG target heading, and the SECURITY lifecycle and support markers. The output records package target, commit, tree, sorted file inventories, SHA-256 hashes, and the verification result. The temporary workspace is removed when verification ends.

Structural checks cover archive paths and private key markers. Repository-development governance assets, such as `AGENTS.md` and the pinned standards under `docs/php-engineering-standards/`, are rejected in either archive. The release review verifies claims and their context, the allocation of CHANGELOG entries and any remaining unreleased changes, support semantics, local links, and archive contents for sensitive data.

The required CI job sets up PHP with the current security floors from the current checkout, checks out `v1.0.0` into `published-1.0.0`, and runs the same guard and tagged verifier. For a future release, run Release Artifact Verification for the new exact target on its actual `main` candidate SHA.

## Verify the historical RC.2 archive

[`maatify/php-persistence:1.0.0-rc.2`](https://packagist.org/packages/maatify/php-persistence#v1.0.0-rc.2) was published from the qualified commit tagged [`v1.0.0-rc.2`](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0-rc.2). The CI job verifies this target separately with the verifier from that tag. Run the same historical check from the root of a current checkout:

```sh
git clone --quiet --branch v1.0.0-rc.2 https://github.com/Maatify-ltd/php-persistence.git published-rc2
bash scripts/historical-release-guard.sh --checkout=published-rc2 --ref=refs/tags/v1.0.0-rc.2 --sha=71dc61548e48fd053376db69149a00bc87069b70 \
  -- composer release:verify -- --target=1.0.0-rc.2 --sha=71dc61548e48fd053376db69149a00bc87069b70
```

## Verify a future target on its candidate commit

The historical checks above run the verifier that was tagged with each published release. A future exact Stable target `X` is verified with the current verifier, from a checkout of the candidate `main` commit, on that same commit:

```sh
composer release:verify -- --target=X --sha=<candidate SHA>
```

The target is an exact Stable SemVer such as `1.1.0`: a range, a tag name or a pre-release is refused. The command builds the `git archive` and the `composer archive` of that commit. The release presentation obligations and their minimum proof modes are declared in the verifier itself (`scripts/release-verification.php`). The command applies the mechanical components: the manifest, the required files and runtime source in both archives (`RP-FILES`), byte equality of both archives with the commit and the allowed paths (`RP-DIST`), the required lines derived from the exact target (the identity line, the install command and its conditional-resolution sentence, the SECURITY lifecycle line), and the CHANGELOG carrier line, the first release heading after `## [Unreleased]`, which must be the only exact undated target section. Both CHANGELOG checks read the same lines outside fenced code blocks; a fence closes only with the same character and at least the same length, and no other Markdown is parsed. Lines are compared by bytes and each must appear once; a repeated line fails, while a competing command in other words, and every other claim, is judged by the Lead's review and not by a parser.

- `RAV A <identifier> PASS|FAIL` reports each mechanical obligation. A failed, missing or unevaluated component is `FAIL` and exits with status 1.
- `RAV EVIDENCE` prints the exact package, target, SHA and tree, the result of each component, both archive hashes and the raw hash of every file of each archive. Retain it outside the candidate tree.
- `RAV MECHANICAL PASS|FAIL` closes the output. It is a mechanical result only. The command reads no semantic verdict and no acceptance, and it never reports a final RAV result.

The semantic components, and the final RAV result for the exact SHA and target, are the Lead's direct review of the raw release-facing files and of that evidence. The Lead records an actual `RAV PASS` on that target's own release thread (the record of `1.2.0` is [#132](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7610999806), and only of `1.2.0`; that of `1.1.0` is [#129](https://github.com/Maatify-ltd/php-persistence/issues/129), and only of `1.1.0`) for that exact target and SHA, naming the SHA-256 of the retained evidence. Published Artifact Verification starts only from such a recorded `RAV PASS`; a mechanical pass alone is not enough. For a newly selected release target, required RAV runs on the actual candidate `main` commit and the exact target ([CI Workflow Standard §2.4](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#24-release-sha-qualification) and [§2.5.4](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#254-historical-artifact-checks-after-publication)); CI records the exact target, SHA and outcome of the automated command, and historical evidence never qualifies the new target. No future target is selected or allocated here, and the published `1.2.0` and `1.1.0` are covered by the historical checks above.

The regression suite covers the results with test-owned specimens that do not read live release documentation, the network or a local tag: `tests/Regression/ReleaseVerificationTest.php` for the mechanical components and `tests/Regression/ReleaseArtifactCliTest.php` for the command on a temporary repository.

## Release evidence handoff

For first-Stable eligibility, follow [Library Presentation Standard §14.1](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/LIBRARY_PRESENTATION_STANDARD.md#141-first-stable-release-gate). When using an exception, obtain Owner approval and an indexed `ACTIVE` decision before qualification. Include an immutable reference to that decision alongside the candidate SHA.

Before requesting publication authorization, record `maatify/php-persistence`, the exact target version, and the actual `main` candidate SHA. Attach separate passing results for [Full Applicable CI](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#24-release-sha-qualification), the [Consumer Verification Harness](CONSUMER_VERIFICATION.md), and [Release Artifact Verification](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#25-release-artifact-verification) for that candidate, along with Strict Lead Acceptance. After external publication, attach [Published Artifact Verification](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#26-published-artifact-verification) for the published target and qualified SHA.

## Published Artifact Verification

For a new target, run the verifier of the candidate commit with the retained RAV evidence: `composer release:verify-published -- --target=X --sha=<qualified SHA> --evidence=<RAV evidence file> --evidence-sha256=<hash named by the Lead acceptance record>`. The hash is the one named by the Lead's recorded `RAV PASS` for that target and SHA. The file must match it, bind the package, target, SHA and tree to a mechanical pass, and carry a passing result for every required mechanical component: a missing, failed or contradictory component is rejected. PAV proves correspondence only and does not re-judge the review. The qualified `git archive` must match the raw file hashes it retains, and the installed distribution must match the retained hashes of the qualified composer archive. The semantic review is not repeated or re-judged and live `main` is not consulted. The historical commands below run the verifier that was tagged with each release.

To verify the published Stable `1.0.0` distribution, run this command from the root of the current checkout. It enters the separate `published-1.0.0` checkout created above and pins the qualified SHA itself.

```sh
(
  cd published-1.0.0 &&
  composer release:verify-published -- --target=1.0.0 --sha=c6aeab8863aa34a43387d0698c42e50841cfa263
)
```

The verifier requires the local release tag to resolve to that SHA. It uses a fresh external Composer project, home, and cache, with scripts and plugins disabled. It checks the resolved Packagist version and both GitHub references, then requires Composer's installed metadata to report `dist` at the expected package path. It checks required files, runtime paths, and release presentation, and compares the complete installed inventory and file bytes with a Git archive of the qualified commit. Missing metadata or files, source fallback, and content differences fail verification.

Save the output and exit status with the release evidence. The verifier records the expected target and Composer configuration separately from the resolution and installed metadata it observes. Those records remain available when a check fails, including when a failed Composer update leaves installed metadata. The content record includes file hashes and differences found during comparison. It hashes unexpected paths and redacts values outside the allowed metadata formats. The final `PAV RESULT` records integrity, the failure stage where applicable, and the cleanup result.

The Consumer Verification Harness supplies separate runtime evidence. Publication State is established by separate external availability evidence. If that evidence still shows the version is available after an integrity failure, it remains Published with integrity `NOT PASS`. If the failure supplies credible evidence that the version no longer resolves or installs, re-verify Publication State and record `RE-VERIFY` while that check is pending. See [CI Workflow Standard §2.6](https://github.com/Maatify-ltd/php-persistence/blob/main/docs/php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md#26-published-artifact-verification).

### Stable 1.2.0 publication check

Verify the published `1.2.0` distribution from the qualified checkout, not from current `main`. The command is self-contained in the same way as the one below: it pins the qualified SHA, takes the absolute path of the retained RAV evidence file from a variable that you set, and runs inside the `published-1.2.0` checkout created above. The hash is the one that the Lead's acceptance record names.

```sh
EVIDENCE_FILE=/absolute/path/to/the/retained/rav-evidence-1.2.0.json
(
  cd published-1.2.0 &&
  composer release:verify-published -- --target=1.2.0 \
    --sha=2b8c10cd4d969d104c424d87b6f5a9cb4425285c \
    --evidence="$EVIDENCE_FILE" \
    --evidence-sha256=dde9e5d1eaac71b5191d2095347bee2733e00cd7ee4524bf625db01372490c66
)
```

The evidence file is the RAV JSON (68057 bytes) recorded on [#132](https://github.com/Maatify-ltd/php-persistence/issues/132) in two parts ([part 1](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7610895919), [part 2](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7610896386)), reassembled without a prefix or a trailing newline and accepted by the [RAV acceptance](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7610999806). The original execution of this check on 2026-12-11 is the [Publication and PAV delivery](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7611356034) with its [original log](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7611356722), and the Lead's [PAV acceptance](https://github.com/Maatify-ltd/php-persistence/issues/132#issuecomment-7611456100) records the independent comparison. The PAV proves that the installed distribution equals the qualified archive; it is not a separate runtime run of the published distribution.

### Stable 1.1.0 publication check

Verify the published `1.1.0` distribution from the qualified checkout, not from current `main`. The command below is self-contained: it pins the qualified SHA, takes the absolute path of the retained RAV evidence file from a variable that you set, and runs inside the `published-1.1.0` checkout created above (so the tag resolves in that checkout). The hash is the one that the Lead's acceptance record names.

```sh
EVIDENCE_FILE=/absolute/path/to/the/retained/rav-evidence-1.1.0.json
(
  cd published-1.1.0 &&
  composer release:verify-published -- --target=1.1.0 \
    --sha=41bf988a10af522168de18a835947309b03b8376 \
    --evidence="$EVIDENCE_FILE" \
    --evidence-sha256=5c044544813e2caacba5b93acc2c5f3777cae9b212a7a9b6173922c565739f84
)
```

The evidence file is the JSON recorded on [#129](https://github.com/Maatify-ltd/php-persistence/issues/129#issuecomment-7336853337), extracted without a prefix or a trailing newline. The original execution of this check on 2026-12-02 and its complete log are retained on the same thread.

### Historical RC.2 publication check

For the earlier release, run its original verifier from a separate checkout at `v1.0.0-rc.2`.

```sh
(
  cd published-rc2 &&
  composer release:verify-published -- --target=1.0.0-rc.2 --sha=71dc61548e48fd053376db69149a00bc87069b70
)
```
