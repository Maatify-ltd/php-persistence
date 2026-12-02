<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use Maatify\PhpPersistence\Tests\Support\Release\StableReleasePresentationFixture as Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release-artifact.php';

/**
 * Release Artifact Verification specimens for the mechanical components, the binding of a recorded Lead acceptance
 * and the gate decision. Every input is test-owned: nothing reads live release documentation, the network or a local
 * tag. A bound acceptance that the tests build is a specimen of the binding checks, never a real review.
 */
final class ReleaseVerificationTest extends TestCase
{
    private const SHA = '1111111111111111111111111111111111111111';

    // -- the mechanical presentation checks ------------------------------------------------------------------------

    /**
     * @param array<string, string> $documents
     * @return array<string, array{status: string, reason: string}>
     */
    private static function assess(array $documents): array
    {
        $all = $documents + Fixture::DOCUMENTS;

        return releaseAssessPresentation(Fixture::TARGET, static fn(string $path): string => $all[$path] ?? '');
    }

    /**
     * @param array<string, array{status: string, reason: string}> $assessment
     * @return list<string>
     */
    private static function failing(array $assessment): array
    {
        return array_keys(array_filter($assessment, static fn(array $status): bool => $status['status'] !== 'PASS'));
    }

    public function testTheQualifiedPresentationPassesEveryMechanicalComponent(): void
    {
        self::assertSame([], self::failing(self::assess([])));
    }

    public function testAnyTargetDerivesItsOwnRequiredLines(): void
    {
        $documents = [
            'README.md' => str_replace('1.1.0', '2.0.0-rc.1', Fixture::DOCUMENTS['README.md']),
            'SECURITY.md' => str_replace('1.1.0', '2.0.0-rc.1', Fixture::DOCUMENTS['SECURITY.md']),
            'CHANGELOG.md' => str_replace('[1.1.0]', '[2.0.0-rc.1]', Fixture::DOCUMENTS['CHANGELOG.md']),
        ];

        self::assertSame([], self::failing(releaseAssessPresentation('2.0.0-rc.1', static fn(string $path): string => $documents[$path] ?? '')));
        self::assertNotSame([], self::failing(self::assess($documents)), 'The same documents do not satisfy another target.');
    }

    public function testANewTargetWithASupportedLineKeepsItsLineAndPresentsTheTargetOnlyAsTheLifecycle(): void
    {
        self::assertSame('PASS', self::assess([])['RP-SEC-LIFECYCLE']['status']);
        self::assertStringContainsString('`1.x` is supported', Fixture::DOCUMENTS['SECURITY.md']);
    }

    public function testACodeExampleThatResemblesATargetHeadingIsJudgedByMeaningNotByForm(): void
    {
        $changelog = str_replace('- Release change.', "- Release change.\n\n```md\n## [9.9.9] - 2030-01-01\n```", Fixture::DOCUMENTS['CHANGELOG.md']);

        self::assertSame([], self::failing(self::assess(['CHANGELOG.md' => $changelog])));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function mechanicalFailures(): iterable
    {
        $documents = Fixture::DOCUMENTS;
        yield 'a wrong exact target in the identity line' => ['RP-ID-TARGET', ['README.md' => str_replace('Stable `1.1.0`', 'Stable `1.0.0`', $documents['README.md'])]];
        yield 'an install command for the wrong target' => ['RP-INSTALL', ['README.md' => str_replace('php-persistence:1.1.0', 'php-persistence:1.0.0', $documents['README.md'])]];
        yield 'a competing install command beside the correct one' => ['RP-INSTALL', ['README.md' => $documents['README.md'] . "\ncomposer require maatify/php-persistence:1.1.0\n"]];
        yield 'a missing conditional-resolution sentence' => ['RP-INSTALL', ['README.md' => str_replace("The following command resolves after this exact version is published on Packagist.\n", '', $documents['README.md'])]];
        yield 'a required line ending in CR' => ['RP-ID-TARGET', ['README.md' => str_replace("\n", "\r\n", $documents['README.md'])]];
        yield 'a dated target heading' => ['RP-CL-STRUCT', ['CHANGELOG.md' => str_replace('## [1.1.0]', '## [1.1.0] - 2026-12-01', $documents['CHANGELOG.md'])]];
        yield 'a missing carrier line' => ['RP-CL-STRUCT', ['CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.0.0] - 2026-07-01\n"]];
        yield 'a misplaced carrier line' => ['RP-CL-STRUCT', ['CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.0.1] - 2026-08-01\n\n## [1.1.0]\n"]];
        yield 'a missing lifecycle line' => ['RP-SEC-LIFECYCLE', ['SECURITY.md' => "# Security Policy\n\nThe support line `1.x` is supported.\n"]];
    }

    /** @param array<string, string> $documents */
    #[DataProvider('mechanicalFailures')]
    public function testAMechanicalFailureCannotBeOverriddenBySemanticAcceptance(string $obligation, array $documents): void
    {
        $assessment = self::assess($documents);

        self::assertContains($obligation, self::failing($assessment));
        $passing = ['RP-MANIFEST' => ['status' => 'PASS', 'reason' => ''], 'RP-FILES' => ['status' => 'PASS', 'reason' => ''], 'RP-DIST' => ['status' => 'PASS', 'reason' => '']];
        $accepted = ['status' => 'PASS', 'reasons' => [], 'recordRef' => 'issue-comment', 'recordSha256' => str_repeat('a', 64)];
        self::assertSame('FAIL', releaseDecide($assessment + $passing, $accepted), 'A recorded acceptance never overrides a failed A component.');
    }

    public function testADatedDuplicateOutsideTheCarrierIsLeftToTheSemanticReview(): void
    {
        $assessment = self::assess(['CHANGELOG.md' => Fixture::DOCUMENTS['CHANGELOG.md'] . "\n## [1.1.0] - 2026-12-01\n"]);

        self::assertSame([], self::failing($assessment), 'The carrier line is intact, so the A component alone cannot reject it.');
    }

    public function testOnlyTheDeclaredCarrierPositionIsChecked(): void
    {
        self::assertSame('## [1.1.0]', releaseChangelogCarrier(Fixture::DOCUMENTS['CHANGELOG.md']));
        self::assertSame('## [2.0.0]', releaseChangelogCarrier("# C\n\n## [Unreleased]\n\n## [2.0.0]\n"));
        self::assertSame('## [1.0.0]', releaseChangelogCarrier("# C\n\n## [1.0.0]\n"));
        self::assertNull(releaseChangelogCarrier("# C\n\n## [Unreleased]\n\nNo release yet.\n"));
    }

    // -- the recorded Lead acceptance ------------------------------------------------------------------------------

    /** @return array{package: string, target: string, sha: string, tree: string, files: list<array{path: string, gitSha256: string, composerSha256: string}>, state: array<array-key, mixed>|null} */
    private static function context(): array
    {
        $files = [];
        foreach (RELEASE_REVIEW_FILES as $path) {
            $files[] = ['path' => $path, 'gitSha256' => hash('sha256', 'g' . $path), 'composerSha256' => hash('sha256', 'c' . $path)];
        }

        return ['package' => 'maatify/php-persistence', 'target' => Fixture::TARGET, 'sha' => self::SHA, 'tree' => sha1('tree'), 'files' => $files, 'state' => Fixture::STATE];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return string Raw acceptance entry.
     */
    private static function entry(array $overrides = [], string $verdict = 'PASS'): string
    {
        $context = self::context();
        $verdicts = [];
        foreach (releaseSemanticIdentifiers() as $identifier) {
            $verdicts[$identifier] = ['verdict' => $verdict, 'location' => 'README.md', 'reason' => 'Read in full from the raw archive bytes.'];
        }
        $entry = [
            'package' => $context['package'],
            'target' => $context['target'],
            'sha' => $context['sha'],
            'tree' => $context['tree'],
            'files' => $context['files'],
            'qualificationState' => Fixture::STATE,
            'recordRef' => 'https://github.com/Maatify-ltd/php-persistence/issues/129#issuecomment-1',
            'recordSha256' => hash('sha256', 'the Lead record bytes'),
            'verdicts' => $verdicts,
        ];

        return json_encode(array_replace($entry, $overrides), JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $reasons */
    private static function mentions(array $reasons, string $fragment): bool
    {
        return str_contains(implode(' | ', $reasons), $fragment);
    }

    public function testACompleteBoundAcceptanceIsTheOnlyInputThatCanPass(): void
    {
        $result = releaseAssessAcceptance(self::context(), [self::entry()]);

        self::assertSame('PASS', $result['status'], implode(' | ', $result['reasons']));
        self::assertSame('https://github.com/Maatify-ltd/php-persistence/issues/129#issuecomment-1', $result['recordRef']);
        self::assertSame(hash('sha256', 'the Lead record bytes'), $result['recordSha256']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function bindingFailures(): iterable
    {
        $wrongFiles = self::context()['files'];
        $wrongFiles[0]['composerSha256'] = str_repeat('0', 64);
        $unlocated = [];
        $partial = [];
        foreach (releaseSemanticIdentifiers() as $identifier) {
            $unlocated[$identifier] = ['verdict' => 'PASS', 'location' => '', 'reason' => 'ok'];
            $partial[$identifier] = ['verdict' => 'PASS', 'location' => 'README.md', 'reason' => 'ok'];
        }
        unset($partial['RP-NO-FALSE-PUB']);

        yield 'another tree' => [['tree' => sha1('other')], 'the tree does not match'];
        yield 'a mismatched archive hash' => [['files' => $wrongFiles], 'an archive hash differs'];
        yield 'files covering only a part of the review set' => [['files' => array_slice(self::context()['files'], 0, 1)], 'does not cover exactly the files'];
        yield 'published versions that differ from the independent state' => [['qualificationState' => ['lifecycle' => 'release-target', 'publishedVersions' => [], 'supportedLines' => [['line' => '1.x', 'evidence' => 'published-support-policy']]]], 'qualification state differs'];
        yield 'supported lines that differ from the independent state' => [['qualificationState' => ['lifecycle' => 'release-target', 'publishedVersions' => [['version' => '1.0.0', 'evidence' => 'packagist-and-github-release']], 'supportedLines' => []]], 'qualification state differs'];
        yield 'a missing verdict' => [['verdicts' => $partial], 'exactly one verdict'];
        yield 'a verdict without a location' => [['verdicts' => $unlocated], 'missing a verdict, location or reason'];
        yield 'a missing record reference' => [['recordRef' => ' '], 'reference to the Lead acceptance record'];
        yield 'a missing record hash' => [['recordSha256' => 'not-a-hash'], 'hash of the Lead acceptance record'];
    }

    /** @param array<string, mixed> $overrides */
    #[DataProvider('bindingFailures')]
    public function testAnAcceptanceThatIsNotBoundToTheCandidateIsNotQualified(array $overrides, string $problem): void
    {
        $result = releaseAssessAcceptance(self::context(), [self::entry($overrides)]);

        self::assertSame('NOT QUALIFIED', $result['status']);
        self::assertNull($result['recordSha256']);
        self::assertTrue(self::mentions($result['reasons'], $problem), implode(' | ', $result['reasons']));
    }

    public function testNoIndependentQualificationStateMeansNotQualified(): void
    {
        $context = self::context();
        $context['state'] = null;

        self::assertTrue(self::mentions(releaseAssessAcceptance($context, [self::entry()])['reasons'], 'no independently established qualification state'));
    }

    public function testAFailVerdictKeepsItsFailAndIsNeverReplacedByAnotherEntrysPass(): void
    {
        $fail = self::entry([], 'FAIL');
        $pass = self::entry(['recordRef' => 'https://example.invalid/second']);

        $only = releaseAssessAcceptance(self::context(), [$fail]);
        self::assertSame('NOT QUALIFIED', $only['status']);
        self::assertTrue(self::mentions($only['reasons'], 'RP-TIME-SCOPE is FAIL'));
        foreach ([[$fail, $pass], [$pass, $fail]] as $entries) {
            $both = releaseAssessAcceptance(self::context(), $entries);
            self::assertSame('NOT QUALIFIED', $both['status']);
            self::assertTrue(self::mentions($both['reasons'], 'more than one entry claims'), 'Duplicate or conflicting acceptance is ambiguity.');
        }
    }

    public function testNoEntryAnUnreadableEntryOrAnotherAttemptsEntryNeverMakesQualification(): void
    {
        $pass = self::entry();

        self::assertTrue(self::mentions(releaseAssessAcceptance(self::context(), [])['reasons'], 'no entry claims'));
        self::assertTrue(self::mentions(releaseAssessAcceptance(self::context(), [self::entry(['sha' => str_repeat('2', 40)]), self::entry(['target' => '1.1.1'])])['reasons'], 'no entry claims'), 'Entries for another SHA or target are not counted.');
        self::assertTrue(self::mentions(releaseAssessAcceptance(self::context(), [$pass, '{'])['reasons'], 'ambiguous'));
        self::assertTrue(self::mentions(releaseAssessAcceptance(self::context(), ['[1]'])['reasons'], 'ambiguous'));
        self::assertSame('PASS', releaseAssessAcceptance(self::context(), [self::entry(['sha' => str_repeat('2', 40)]), $pass])['status'], 'An entry of another attempt is ignored.');
    }

    // -- the gate decision -----------------------------------------------------------------------------------------

    /** @return array<string, array{status: string, reason: string}> */
    private static function passing(): array
    {
        $statuses = [];
        foreach (releaseMechanicalIdentifiers() as $identifier) {
            $statuses[$identifier] = ['status' => 'PASS', 'reason' => ''];
        }

        return $statuses;
    }

    public function testTheGateResultFollowsTheStandardsTable(): void
    {
        $pass = ['status' => 'PASS', 'reasons' => [], 'recordRef' => 'ref', 'recordSha256' => str_repeat('a', 64)];
        $missing = ['status' => 'NOT QUALIFIED', 'reasons' => ['none'], 'recordRef' => null, 'recordSha256' => null];
        $failed = self::passing();
        $failed['RP-DIST'] = ['status' => 'FAIL', 'reason' => 'bytes differ'];
        $inconclusive = self::passing();
        unset($inconclusive['RP-FILES']);

        self::assertSame('RAV PASS', releaseDecide(self::passing(), $pass));
        self::assertSame('NOT QUALIFIED', releaseDecide(self::passing(), $missing));
        self::assertSame('FAIL', releaseDecide($failed, $pass));
        self::assertSame('FAIL', releaseDecide($inconclusive, $pass), 'A missing A component is FAIL.');
        self::assertSame('FAIL', releaseDecide($failed, $missing), 'A mechanical failure stays FAIL, not NOT QUALIFIED.');
    }

    public function testTheMinimumModesAreTheOnlyModesAndAreNotConfigurable(): void
    {
        self::assertSame(['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-CL-STRUCT', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'], releaseMechanicalIdentifiers());
        self::assertSame(['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE', 'RP-NO-FALSE-PUB', 'RP-TIME-SCOPE', 'RP-CL-SEMANTIC'], releaseSemanticIdentifiers());
        self::assertSame(10, count(RELEASE_REQUIRED_MODES), 'Every release presentation obligation is declared once.');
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

    public function testEveryReviewFileIsShippedInTheArchive(): void
    {
        self::assertSame([], array_values(array_diff(RELEASE_REVIEW_FILES, RELEASE_FILES)));
    }
}
