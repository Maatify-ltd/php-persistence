<?php

declare(strict_types=1);

namespace Maatify\PhpPersistence\Tests\Regression;

use Maatify\PhpPersistence\Tests\Support\Release\StableReleasePresentationFixture as Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/release-artifact.php';

/**
 * Release Artifact Verification specimens for the mechanical components. Every input is test-owned: nothing reads live
 * release documentation, the network or a local tag. The semantic components are the Lead's record and are not
 * simulated here.
 */
final class ReleaseVerificationTest extends TestCase
{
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

    public function testAnyStableTargetDerivesItsOwnRequiredLines(): void
    {
        $documents = [
            'README.md' => str_replace('1.1.0', '2.0.0', Fixture::DOCUMENTS['README.md']),
            'SECURITY.md' => str_replace('1.1.0', '2.0.0', Fixture::DOCUMENTS['SECURITY.md']),
            'CHANGELOG.md' => str_replace('[1.1.0]', '[2.0.0]', Fixture::DOCUMENTS['CHANGELOG.md']),
        ];

        self::assertSame([], self::failing(releaseAssessPresentation('2.0.0', static fn(string $path): string => $documents[$path] ?? '')));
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
        yield 'the declared install line repeated' => ['RP-INSTALL', ['README.md' => $documents['README.md'] . "\ncomposer require maatify/php-persistence:1.1.0\n"]];
        yield 'a missing conditional-resolution sentence' => ['RP-INSTALL', ['README.md' => str_replace("The following command resolves after this exact version is published on Packagist.\n", '', $documents['README.md'])]];
        yield 'a required line ending in CR' => ['RP-ID-TARGET', ['README.md' => str_replace("\n", "\r\n", $documents['README.md'])]];
        yield 'a dated target heading' => ['RP-CL-STRUCT', ['CHANGELOG.md' => str_replace('## [1.1.0]', '## [1.1.0] - 2026-12-01', $documents['CHANGELOG.md'])]];
        yield 'a missing carrier line' => ['RP-CL-STRUCT', ['CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.0.0] - 2026-07-01\n"]];
        yield 'the exact undated section repeated' => ['RP-CL-STRUCT', ['CHANGELOG.md' => $documents['CHANGELOG.md'] . "\n## [1.1.0]\n\nA repeated section.\n"]];
        yield 'a misplaced carrier line' => ['RP-CL-STRUCT', ['CHANGELOG.md' => "# Changelog\n\n## [Unreleased]\n\n## [1.0.1] - 2026-08-01\n\n## [1.1.0]\n"]];
        yield 'a missing lifecycle line' => ['RP-SEC-LIFECYCLE', ['SECURITY.md' => "# Security Policy\n\nThe support line `1.x` is supported.\n"]];
    }

    /** @param array<string, string> $documents */
    #[DataProvider('mechanicalFailures')]
    public function testAMechanicalFailureFailsTheGate(string $obligation, array $documents): void
    {
        $assessment = self::assess($documents);

        self::assertContains($obligation, self::failing($assessment));
        $passing = ['RP-MANIFEST' => ['status' => 'PASS', 'reason' => ''], 'RP-FILES' => ['status' => 'PASS', 'reason' => ''], 'RP-DIST' => ['status' => 'PASS', 'reason' => '']];
        self::assertFalse(releaseMechanicalPasses($assessment + $passing));
    }

    public function testAnExampleThatShowsTheExactHeadingInsideACodeBlockIsNotASection(): void
    {
        $changelog = str_replace('- Release change.', "- Release change.\n\n```md\n## [1.1.0]\n```\n\n~~~\n## [1.1.0]\n~~~", Fixture::DOCUMENTS['CHANGELOG.md']);

        self::assertSame(1, releaseChangelogTargetCount($changelog, '1.1.0'));
        self::assertSame([], self::failing(self::assess(['CHANGELOG.md' => $changelog])), 'A correct example is not rejected for its form.');
        self::assertSame(2, releaseChangelogTargetCount(Fixture::DOCUMENTS['CHANGELOG.md'] . "\n## [1.1.0]\n", '1.1.0'));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function changelogExamples(): iterable
    {
        yield 'a fenced example before the first real section' => ["# C\n\n```md\n## [2.0.0]\n```\n\n## [1.1.0]\n\n- Change.\n", '1.1.0', true];
        yield 'a fenced example of the target before a misplaced real section' => ["# C\n\n## [Unreleased]\n\n```md\n## [1.1.0]\n```\n\n## [1.0.0] - 2026-07-01\n\n## [1.1.0]\n", '1.1.0', false];
        yield 'a tilde fence holding backticks and the target heading' => ["# C\n\n## [Unreleased]\n\n## [1.1.0]\n\n~~~~md\n```\n## [1.1.0]\n```\n~~~~\n\n## [1.0.0] - 2026-07-01\n", '1.1.0', true];
        yield 'a longer backtick fence that a shorter one does not close' => ["# C\n\n## [Unreleased]\n\n## [1.1.0]\n\n````md\n```\n## [1.1.0]\n````\n", '1.1.0', true];
        yield 'an unclosed fence hides the rest of the document' => ["# C\n\n## [Unreleased]\n\n```md\n## [1.1.0]\n", '1.1.0', false];
        yield 'the exact section repeated outside any fence' => ["# C\n\n## [Unreleased]\n\n## [1.1.0]\n\n## [1.1.0]\n", '1.1.0', false];
    }

    #[DataProvider('changelogExamples')]
    public function testPositionAndUniquenessReadTheSameLinesOutsideFencedExamples(string $changelog, string $target, bool $passes): void
    {
        $status = releaseAssessPresentation($target, static fn(string $path): string => $path === 'CHANGELOG.md' ? $changelog : '')['RP-CL-STRUCT']['status'];

        self::assertSame($passes ? 'PASS' : 'FAIL', $status);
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

    // -- the gate -------------------------------------------------------------------------------------------------

    /** @return array<string, array{status: string, reason: string}> */
    private static function passing(): array
    {
        $statuses = [];
        foreach (releaseMechanicalIdentifiers() as $identifier) {
            $statuses[$identifier] = ['status' => 'PASS', 'reason' => ''];
        }

        return $statuses;
    }

    public function testTheGatePassesOnlyWhenEveryMechanicalComponentPasses(): void
    {
        $failed = self::passing();
        $failed['RP-DIST'] = ['status' => 'FAIL', 'reason' => 'bytes differ'];
        $inconclusive = self::passing();
        unset($inconclusive['RP-FILES']);
        $unevaluated = self::passing();
        $unevaluated['RP-MANIFEST'] = ['status' => 'FAIL', 'reason' => 'not evaluated'];

        self::assertTrue(releaseMechanicalPasses(self::passing()));
        self::assertFalse(releaseMechanicalPasses($failed));
        self::assertFalse(releaseMechanicalPasses($inconclusive), 'A missing component is a failure.');
        self::assertFalse(releaseMechanicalPasses($unevaluated), 'An unevaluated component is a failure.');
        self::assertFalse(releaseMechanicalPasses([]));
    }

    public function testTheMinimumModesAreTheOnlyModesAndAreNotConfigurable(): void
    {
        self::assertSame(['RP-MANIFEST', 'RP-FILES', 'RP-DIST', 'RP-CL-STRUCT', 'RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE'], releaseMechanicalIdentifiers());
        self::assertSame(['RP-ID-TARGET', 'RP-INSTALL', 'RP-SEC-LIFECYCLE', 'RP-NO-FALSE-PUB', 'RP-TIME-SCOPE', 'RP-CL-SEMANTIC'], releaseSemanticIdentifiers());
        self::assertSame(10, count(RELEASE_REQUIRED_MODES), 'Every release presentation obligation is declared once.');
    }

    public function testTargetValidationAcceptsOnlyExactStableSemVer(): void
    {
        foreach (['1.1.0', '10.20.30', '0.0.1'] as $valid) {
            self::assertTrue(releaseTargetIsValid($valid), $valid);
        }
        foreach (['v1.1.0', '1.1', '^1.1.0', '01.1.0', '1.1.0+meta', '1.1.0-rc.1', ''] as $invalid) {
            self::assertFalse(releaseTargetIsValid($invalid), $invalid);
        }
    }

    public function testEveryExampleFileOfTheArchiveIsRequired(): void
    {
        $examples = array_map(static fn(string $path): string => 'examples/' . $path, array_values(array_filter(scandir(dirname(__DIR__, 2) . '/examples') ?: [], static fn(string $name): bool => str_ends_with($name, '.php'))));

        self::assertSame([], array_values(array_diff($examples, RELEASE_FILES)), 'A required file list that omits a shipped example cannot prove RP-FILES.');
    }
}
