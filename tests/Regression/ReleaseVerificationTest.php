<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use Maatify\PhpPersistence\Tests\Support\Release\StableReleasePresentationFixture as Fixture;
use Maatify\PhpPersistence\Tooling\ReleaseObligationFailure;
use Maatify\PhpPersistence\Tooling\ReleaseReviewAuthority;
use Maatify\PhpPersistence\Tooling\ReleaseUndeclaredAuthority;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release-artifact.php';

/**
 * Release Artifact Verification specimens for the verification profile, the mechanical `A` components, the
 * Semantic Review Record bindings and the gate decision. Every input is test-owned: nothing reads live release
 * documentation, the network or a local tag. The authority is a test fixture, never a production mechanism.
 */
final class ReleaseVerificationTest extends TestCase
{
    private const SHA = '1111111111111111111111111111111111111111';

    // -- the verification profile ---------------------------------------------------------------------------------

    public function testTheCompleteProfileIsAccepted(): void
    {
        $profile = releaseProfileParse(Fixture::profileJson());

        self::assertEquals(RELEASE_REQUIRED_MODES, $profile['obligations']);
    }

    public function testTheRepositoryProfileIsValidAndDeclaresItsOwnLocation(): void
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/' . RELEASE_PROFILE_PATH);
        self::assertIsString($contents);
        $profile = releaseProfileParse($contents);

        self::assertContains(RELEASE_PROFILE_PATH, $profile['reviewFiles']);
        self::assertContains(RELEASE_PROFILE_PATH, RELEASE_FILES);
        self::assertEquals(RELEASE_REQUIRED_MODES, $profile['obligations'], 'The profile never lowers the Standard\'s minimum modes.');
    }

    /**
     * Applies one change to the complete test profile and returns its JSON.
     *
     * @param list<int|string> $path
     * @param 'set'|'append'|'remove' $operation
     */
    private static function mutated(array $path, string $operation, mixed $value = null): string
    {
        $profile = Fixture::profile();
        $node = &$profile;
        foreach ($path as $key) {
            if (!is_array($node)) {
                throw new \LogicException('The mutation path leaves the profile.');
            }
            $node = &$node[$key];
        }
        match ($operation) {
            'set' => $node = $value,
            'append' => is_array($node) ? $node[] = $value : throw new \LogicException('Cannot append to a scalar.'),
            'remove' => is_array($node) ? array_pop($node) : throw new \LogicException('Cannot remove from a scalar.'),
        };
        unset($node);

        return json_encode($profile, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidProfiles(): iterable
    {
        yield 'an omitted obligation' => [self::mutated(['obligations'], 'remove')];
        yield 'an obligation mapped twice' => [self::mutated(['obligations'], 'append', ['id' => 'RP-MANIFEST', 'mode' => 'A', 'evidence' => 'x'])];
        yield 'an unknown obligation' => [self::mutated(['obligations'], 'append', ['id' => 'RP-INVENTED', 'mode' => 'A', 'evidence' => 'x'])];
        yield 'an unknown mode' => [self::mutated(['obligations', 0, 'mode'], 'set', 'C')];
        yield 'a required component replaced, A to B' => [self::mutated(['obligations', 0, 'mode'], 'set', 'B')];
        yield 'a required component replaced, A+B to B' => [self::mutated(['obligations', 3, 'mode'], 'set', 'B')];
        yield 'an obligation without evidence' => [self::mutated(['obligations', 0, 'evidence'], 'set', ' ')];
        yield 'an exemption' => [self::mutated(['obligations', 1, 'notApplicable'], 'set', true)];
        yield 'a recorded result' => [self::mutated(['obligations', 1, 'result'], 'set', 'PASS')];
        yield 'a literal carried by a semantic-only obligation' => [self::mutated(['literals', 0, 'obligation'], 'set', 'RP-NO-FALSE-PUB')];
        yield 'a historical literal with a target placeholder' => [self::mutated(['literals'], 'append', ['obligation' => 'RP-INSTALL', 'file' => 'README.md', 'kind' => 'block', 'text' => 'composer require x:{target}', 'historical' => true])];
        yield 'a literal file that review does not read in full' => [self::mutated(['literals', 0, 'file'], 'set', 'docs/other.md')];
        yield 'a raised mode that the verifier does not implement, A to A+B' => [self::mutated(['obligations', 0, 'mode'], 'set', 'A+B')];
        yield 'a raised mode that the verifier does not implement, B to A+B' => [self::mutated(['obligations', 5, 'mode'], 'set', 'A+B')];
        yield 'an unsupported carrier' => [self::mutated(['changelogCarrier'], 'set', 'anywhere')];
    }

    #[DataProvider('invalidProfiles')]
    public function testAnInvalidProfileFailsBeforeAnyObligationIsJudged(string $json): void
    {
        $this->expectException(ReleaseObligationFailure::class);

        releaseProfileParse($json);
    }

    // -- the mechanical presentation checks ------------------------------------------------------------------------

    /**
     * @param array<string, string> $documents
     * @param array<string, mixed>|null $profile
     * @return array{a: array<string, array{status: string, reason: string}>}
     */
    private static function assess(array $documents, ?array $profile = null): array
    {
        $parsed = releaseProfileParse(json_encode($profile ?? Fixture::profile(), JSON_THROW_ON_ERROR));
        $all = $documents + Fixture::DOCUMENTS;

        return releaseAssessPresentation($parsed, Fixture::TARGET, static fn(string $path): string => $all[$path] ?? '');
    }

    /**
     * @param array{a: array<string, array{status: string, reason: string}>} $assessment
     * @return list<string>
     */
    private static function failing(array $assessment): array
    {
        return array_keys(array_filter($assessment['a'], static fn(array $status): bool => $status['status'] !== 'PASS'));
    }

    public function testTheQualifiedPresentationPassesEveryMechanicalComponent(): void
    {
        self::assertSame([], self::failing(self::assess([])));
    }

    public function testANewTargetWithASupportedLineKeepsItsLineAndPresentsTheTargetOnlyAsTheLifecycle(): void
    {
        $assessment = self::assess([]);

        self::assertSame('PASS', $assessment['a']['RP-SEC-LIFECYCLE']['status']);
        self::assertStringContainsString('`1.x` is supported', Fixture::DOCUMENTS['SECURITY.md']);
    }

    public function testADeclaredHistoricalInstallBlockIsAcceptedOnceAndExactly(): void
    {
        $historical = "composer require maatify/php-persistence:1.0.0\n";
        $profile = Fixture::profile([['obligation' => 'RP-INSTALL', 'file' => 'README.md', 'kind' => 'block', 'text' => $historical, 'historical' => true]]);
        $readme = Fixture::DOCUMENTS['README.md'] . "\n\nInstalled before 2026-07-01:\n\n" . $historical;

        self::assertSame([], self::failing(self::assess(['README.md' => $readme], $profile)));
        self::assertContains('RP-INSTALL', self::failing(self::assess(['README.md' => $readme . "\n" . $historical], $profile)), 'A declared block appearing twice fails.');
        self::assertContains('RP-INSTALL', self::failing(self::assess([], $profile)), 'A declared block that is absent fails.');
    }

    public function testLiteralsAreComparedByBytesWithoutLineEndingNormalization(): void
    {
        $crlf = str_replace("\n", "\r\n", Fixture::DOCUMENTS['README.md']);

        self::assertContains('RP-ID-TARGET', self::failing(self::assess(['README.md' => $crlf])), 'A line ending in CR is not the declared line.');
        self::assertSame(0, releaseLiteralCount("a\r\nb", 'line', 'a'));
        self::assertSame(1, releaseLiteralCount("a\nb", 'line', 'a'));
        self::assertSame(1, releaseLiteralCount("x a\r\nb y", 'block', "a\r\nb"));
    }

    public function testOnlyTheDeclaredCarrierPositionIsCheckedAndOtherHeadingsAreLeftToReview(): void
    {
        self::assertSame('## [1.1.0]', releaseChangelogCarrier(Fixture::DOCUMENTS['CHANGELOG.md']));
        self::assertSame('## [2.0.0]', releaseChangelogCarrier("# C\n\n## [Unreleased]\n\n## [2.0.0]\n"));
        self::assertSame('## [1.0.0]', releaseChangelogCarrier("# C\n\n## [1.0.0]\n"), 'Without an Unreleased heading the first release heading is the carrier.');
        self::assertNull(releaseChangelogCarrier("# C\n\n## [Unreleased]\n\nNo release yet.\n"));
    }

    public function testACodeExampleThatResemblesATargetHeadingIsJudgedByMeaningNotByForm(): void
    {
        $changelog = str_replace("- Release change.", "- Release change.\n\n```md\n## [9.9.9] - 2030-01-01\n```", Fixture::DOCUMENTS['CHANGELOG.md']);

        self::assertSame([], self::failing(self::assess(['CHANGELOG.md' => $changelog])));
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function mechanicalFailures(): iterable
    {
        $documents = Fixture::DOCUMENTS;
        yield 'a wrong exact target in the identity line' => ['RP-ID-TARGET', ['README.md' => str_replace('Stable `1.1.0`', 'Stable `1.0.0`', $documents['README.md'])], 'identity'];
        yield 'an install command for the wrong target' => ['RP-INSTALL', ['README.md' => str_replace('php-persistence:1.1.0', 'php-persistence:1.0.0', $documents['README.md'])], 'install'];
        yield 'a competing install command beside the correct one' => ['RP-INSTALL', ['README.md' => $documents['README.md'] . "\ncomposer require maatify/php-persistence:1.1.0\n"], 'duplicate'];
        yield 'a missing conditional-resolution sentence' => ['RP-INSTALL', ['README.md' => str_replace("The following command resolves after this exact version is published on Packagist.\n", '', $documents['README.md'])], 'condition'];
        yield 'a dated target heading' => ['RP-CL-STRUCT', ['CHANGELOG.md' => str_replace('## [1.1.0]', '## [1.1.0] - 2026-12-01', $documents['CHANGELOG.md'])], 'dated'];
        yield 'a missing carrier line' => ['RP-CL-STRUCT', ['CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.0.0] - 2026-07-01\n"], 'missing'];
        yield 'a misplaced carrier line' => ['RP-CL-STRUCT', ['CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.0.1] - 2026-08-01\n\n## [1.1.0]\n"], 'misplaced'];
        yield 'a missing lifecycle line' => ['RP-SEC-LIFECYCLE', ['SECURITY.md' => "# Security Policy\n\nThe support line `1.x` is supported.\n"], 'lifecycle'];
    }

    /** @param array<string, string> $documents */
    #[DataProvider('mechanicalFailures')]
    public function testAMechanicalFailureCannotBeOverriddenBySemanticReview(string $obligation, array $documents, string $why): void
    {
        $assessment = self::assess($documents);

        self::assertContains($obligation, self::failing($assessment), $why);
        $decision = releaseDecide(
            $assessment['a'] + ['RP-MANIFEST' => ['status' => 'PASS', 'reason' => ''], 'RP-FILES' => ['status' => 'PASS', 'reason' => ''], 'RP-DIST' => ['status' => 'PASS', 'reason' => '']],
            ['status' => 'PASS', 'reasons' => [], 'acceptedRecordSha256' => str_repeat('a', 64)],
            [],
        );
        self::assertSame('FAIL', $decision['result'], 'A passing semantic review never overrides a failed A component.');
    }

    public function testADatedDuplicateOutsideTheCarrierIsLeftToSemanticReviewAndCannotPassWithoutIt(): void
    {
        $assessment = self::assess(['CHANGELOG.md' => Fixture::DOCUMENTS['CHANGELOG.md'] . "\n## [1.1.0] - 2026-12-01\n"]);

        self::assertSame([], self::failing($assessment), 'The carrier line is intact, so the A component alone cannot reject it.');
        $decision = releaseDecide($assessment['a'] + self::passing(), ['status' => 'NOT QUALIFIED', 'reasons' => ['RP-CL-SEMANTIC is FAIL'], 'acceptedRecordSha256' => null], []);
        self::assertSame('NOT QUALIFIED', $decision['result']);
    }

    public function testAnUndeclaredCarrierIsInconclusiveAndFails(): void
    {
        self::assertContains('RP-SEC-LIFECYCLE', self::failing(self::assess([], Fixture::profile(without: 'RP-SEC-LIFECYCLE'))));
    }

    // -- the Semantic Review Record --------------------------------------------------------------------------------

    /** @return array{package: string, target: string, sha: string, profileBlob: string, files: list<array{path: string, blob: string, gitSha256: string, composerSha256: string}>, state: array<array-key, mixed>|null} */
    private static function context(): array
    {
        $files = [];
        foreach (releaseProfileParse(Fixture::profileJson())['reviewFiles'] as $path) {
            $files[] = ['path' => $path, 'blob' => sha1($path), 'gitSha256' => hash('sha256', 'g' . $path), 'composerSha256' => hash('sha256', 'c' . $path)];
        }

        return ['package' => 'maatify/php-persistence', 'target' => Fixture::TARGET, 'sha' => self::SHA, 'profileBlob' => sha1('docs/release/verification-profile.json'), 'files' => $files, 'state' => Fixture::STATE];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return string Raw record bytes.
     */
    private static function record(array $overrides = []): string
    {
        $context = self::context();
        $verdicts = [];
        foreach (releaseSemanticIdentifiers() as $identifier) {
            $verdicts[$identifier] = ['verdict' => 'PASS', 'location' => 'README.md', 'reason' => 'Reviewed in full from the raw archive bytes.'];
        }
        $record = [
            'package' => $context['package'],
            'target' => $context['target'],
            'sha' => $context['sha'],
            'qualificationState' => Fixture::STATE,
            'profile' => ['path' => 'docs/release/verification-profile.json', 'blob' => $context['profileBlob']],
            'files' => $context['files'],
            'method' => 'raw-archive-bytes',
            'verdicts' => $verdicts,
            'reviewer' => ['identity' => 'fixture-reviewer'],
            'reviewedAt' => '2026-12-02T10:00:00Z',
        ];

        return json_encode(array_replace($record, $overrides), JSON_THROW_ON_ERROR);
    }

    private static function authority(bool $authenticates = true, bool $authority = true, bool $independent = true): ReleaseReviewAuthority
    {
        return new class ($authenticates, $authority, $independent) implements ReleaseReviewAuthority {
            public function __construct(private readonly bool $authenticates, private readonly bool $authority, private readonly bool $independent) {}

            public function authenticates(string $recordBytes): bool
            {
                return $this->authenticates;
            }

            public function holdsAuthority(string $reviewer, string $package, string $target): bool
            {
                return $this->authority;
            }

            public function isIndependent(string $reviewer, string $sha, string $target): bool
            {
                return $this->independent;
            }
        };
    }

    public function testExactlyOneValidAuthenticatedRecordWithTheRetainedHashPasses(): void
    {
        $record = self::record();

        $result = releaseVerifySemantic(self::context(), [$record], hash('sha256', $record), self::authority());

        self::assertSame('PASS', $result['status'], implode(' | ', $result['reasons']));
        self::assertSame(hash('sha256', $record), $result['acceptedRecordSha256']);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function invalidRecords(): iterable
    {
        $wrongFiles = self::context()['files'];
        $wrongFiles[0]['composerSha256'] = str_repeat('0', 64);
        $partialFiles = array_slice(self::context()['files'], 0, 1);
        $failVerdicts = [];
        foreach (releaseSemanticIdentifiers() as $identifier) {
            $failVerdicts[$identifier] = ['verdict' => 'PASS', 'location' => 'README.md', 'reason' => 'ok'];
        }
        $failVerdicts['RP-TIME-SCOPE']['verdict'] = 'FAIL';
        $missingVerdict = $failVerdicts;
        $missingVerdict['RP-TIME-SCOPE']['verdict'] = 'PASS';
        unset($missingVerdict['RP-NO-FALSE-PUB']);
        $unlocated = $failVerdicts;
        $unlocated['RP-TIME-SCOPE'] = ['verdict' => 'PASS', 'location' => '', 'reason' => 'ok'];

        yield 'a record for another SHA' => ['sha', ['sha' => str_repeat('2', 40)]];
        yield 'a record for another target' => ['target', ['target' => '1.1.1']];
        yield 'a mismatched archive hash' => ['hash', ['files' => $wrongFiles]];
        yield 'a record covering only a part of the review files' => ['partial', ['files' => $partialFiles]];
        yield 'a profile blob that differs' => ['profile', ['profile' => ['path' => 'docs/release/verification-profile.json', 'blob' => sha1('other')]]];
        yield 'published versions that differ from the independent state' => ['state', ['qualificationState' => ['lifecycle' => 'release-target', 'publishedVersions' => [], 'supportedLines' => [['line' => '1.x', 'evidence' => 'published-support-policy']]]]];
        yield 'supported lines that differ from the independent state' => ['lines', ['qualificationState' => ['lifecycle' => 'release-target', 'publishedVersions' => [['version' => '1.0.0', 'evidence' => 'packagist-and-github-release']], 'supportedLines' => []]]];
        yield 'a FAIL verdict' => ['verdict', ['verdicts' => $failVerdicts]];
        yield 'a missing verdict' => ['missing-verdict', ['verdicts' => $missingVerdict]];
        yield 'a verdict without a location' => ['location', ['verdicts' => $unlocated]];
        yield 'a method other than raw archive bytes' => ['method', ['method' => 'rendered']];
        yield 'a missing reviewer identity' => ['reviewer', ['reviewer' => []]];
        yield 'a missing time of review' => ['time', ['reviewedAt' => 'yesterday']];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('invalidRecords')]
    public function testAnInvalidRecordIsNotQualified(string $why, array $overrides): void
    {
        $record = self::record($overrides);

        $result = releaseVerifySemantic(self::context(), [$record], hash('sha256', $record), self::authority());

        self::assertSame('NOT QUALIFIED', $result['status'], $why);
        self::assertNull($result['acceptedRecordSha256']);
    }

    public function testAnUnauthenticatedUnauthorizedOrDependentRecordIsNotQualified(): void
    {
        $record = self::record();
        foreach ([self::authority(authenticates: false), self::authority(authority: false), self::authority(independent: false), new ReleaseUndeclaredAuthority()] as $authority) {
            self::assertSame('NOT QUALIFIED', releaseVerifySemantic(self::context(), [$record], hash('sha256', $record), $authority)['status']);
        }
    }

    public function testAMissingInvalidOrUnboundRecordSetIsNotQualified(): void
    {
        $record = self::record();

        self::assertSame('NOT QUALIFIED', releaseVerifySemantic(self::context(), [], null, self::authority())['status'], 'No record.');
        self::assertSame('NOT QUALIFIED', releaseVerifySemantic(self::context(), ['{'], hash('sha256', '{'), self::authority())['status'], 'A record that is not JSON.');
        self::assertSame('NOT QUALIFIED', releaseVerifySemantic(self::context(), [$record], null, self::authority())['status'], 'No retained hash.');
        self::assertSame('NOT QUALIFIED', releaseVerifySemantic(self::context(), [$record], hash('sha256', 'other bytes'), self::authority())['status'], 'Retrieved bytes differ from the retained hash.');
    }

    public function testMoreThanOneValidRecordIsNotQualifiedButAnInvalidatedOneIsOnlyHistory(): void
    {
        $first = self::record();
        $second = self::record(['reviewedAt' => '2026-12-02T11:00:00Z']);
        $invalid = self::record(['sha' => str_repeat('2', 40)]);

        $two = releaseVerifySemantic(self::context(), [$first, $second], hash('sha256', $first), self::authority());
        $withHistory = releaseVerifySemantic(self::context(), [$invalid, $first], hash('sha256', $first), self::authority());

        self::assertSame('NOT QUALIFIED', $two['status'], 'Non-substitution: exactly one valid record.');
        self::assertSame('PASS', $withHistory['status'], 'A record for another SHA is kept as history and is not counted.');
    }

    public function testNoIndependentQualificationStateMeansNotQualified(): void
    {
        $context = self::context();
        $context['state'] = null;
        $record = self::record();

        self::assertSame('NOT QUALIFIED', releaseVerifySemantic($context, [$record], hash('sha256', $record), self::authority())['status']);
    }

    public function testTheProductionCommandBindsNoAuthorityAndCannotAcceptARecord(): void
    {
        $record = self::record();

        $result = releaseVerifySemantic(self::context(), [$record], hash('sha256', $record), new ReleaseUndeclaredAuthority());

        self::assertSame('NOT QUALIFIED', $result['status']);
        self::assertStringContainsString('authentication', implode(' ', $result['reasons']));
    }

    // -- the gate decision -----------------------------------------------------------------------------------------

    /** @return array<string, array{status: string, reason: string}> */
    private static function passing(): array
    {
        $statuses = [];
        foreach (RELEASE_REQUIRED_MODES as $identifier => $mode) {
            if (in_array('A', releaseModeComponents($mode) ?? [], true)) {
                $statuses[$identifier] = ['status' => 'PASS', 'reason' => ''];
            }
        }

        return $statuses;
    }

    public function testTheGateResultFollowsTheStandardsTable(): void
    {
        $pass = ['status' => 'PASS', 'reasons' => [], 'acceptedRecordSha256' => str_repeat('a', 64)];
        $missing = ['status' => 'NOT QUALIFIED', 'reasons' => ['none'], 'acceptedRecordSha256' => null];
        $failed = self::passing();
        $failed['RP-DIST'] = ['status' => 'FAIL', 'reason' => 'bytes differ'];
        $inconclusive = self::passing();
        unset($inconclusive['RP-FILES']);

        self::assertSame('RAV PASS', releaseDecide(self::passing(), $pass, [])['result']);
        self::assertSame('NOT QUALIFIED', releaseDecide(self::passing(), $missing, [])['result']);
        self::assertSame('FAIL', releaseDecide($failed, $pass, [])['result']);
        self::assertSame('FAIL', releaseDecide($inconclusive, $pass, [])['result'], 'A missing A component is FAIL.');
    }

    public function testALocalPolicyFailureNeverVetoesCentralConformanceUnlessADecisionBlocksIt(): void
    {
        $pass = ['status' => 'PASS', 'reasons' => [], 'acceptedRecordSha256' => str_repeat('a', 64)];

        $advisory = releaseDecide(self::passing(), $pass, [['id' => 'lexical', 'status' => 'FAIL', 'blocking' => false]]);
        $blocking = releaseDecide(self::passing(), $pass, [['id' => 'lexical', 'status' => 'FAIL', 'blocking' => true]]);

        self::assertSame(['RAV PASS', 'CONFORMANT', 'ADVISORY FAIL'], [$advisory['result'], $advisory['central'], $advisory['local']]);
        self::assertSame(['NOT QUALIFIED', 'CONFORMANT', 'BLOCKED'], [$blocking['result'], $blocking['central'], $blocking['local']], 'Blocked by local policy while CENTRAL stays conformant.');
    }

    public function testTargetValidationAcceptsOnlyExactSemVer(): void
    {
        foreach (['1.1.0', '1.1.0-rc.1', '10.20.30'] as $valid) {
            self::assertTrue(releaseTargetIsValid($valid), $valid);
        }
        foreach (['v1.1.0', '1.1', '^1.1.0', '01.1.0', '1.1.0+meta', ''] as $invalid) {
            self::assertFalse(releaseTargetIsValid($invalid), $invalid);
        }
    }

    public function testEveryExampleFileOfTheArchiveIsRequired(): void
    {
        $examples = array_map(static fn(string $path): string => 'examples/' . $path, array_values(array_filter(scandir(dirname(__DIR__, 2) . '/examples') ?: [], static fn(string $name): bool => str_ends_with($name, '.php'))));

        self::assertSame([], array_values(array_diff($examples, RELEASE_FILES)), 'A required file list that omits a shipped example cannot prove RP-FILES.');
    }
}
