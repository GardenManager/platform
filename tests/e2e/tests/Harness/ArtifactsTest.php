<?php

declare(strict_types=1);

namespace GardenManager\E2e\Tests\Harness;

use GardenManager\E2e\Tests\Fixture\Artifacts\FailingPagesTest;
use PHPUnit\Framework\TestCase;

final class ArtifactsTest extends TestCase
{
    private const array FAILED_TESTS = ['testAnExpectationOfPlaywrightFails', 'testAnAssertionOfPhpunitFails', 'testAnExceptionEndsTheTest'];

    public function testATestThatDoesNotPassLeavesTheArtifactsOfItsPageAndTheFilesItKeptAndOneThatPassesNone(): void
    {
        $artifacts = sprintf('%s/e2e/artifacts-check-%s', sys_get_temp_dir(), bin2hex(random_bytes(4)));
        self::assertTrue(mkdir($artifacts, 0o700, true));

        [$status, $output] = self::runFixtures($artifacts);

        self::assertNotSame(0, $status, $output);
        self::assertStringContainsString('Tests: 4,', $output);
        self::assertStringContainsString('Errors: 1, Failures: 2.', $output);
        self::assertSame(['FailingPagesTest'], self::entries($artifacts), 'only the failed tests left artifacts');
        $failed = self::FAILED_TESTS;
        sort($failed);
        self::assertSame($failed, self::entries($artifacts . '/FailingPagesTest'));
        foreach (self::FAILED_TESTS as $test) {
            $directory = sprintf('%s/FailingPagesTest/%s', $artifacts, $test);
            $kept = 'testAnAssertionOfPhpunitFails' === $test ? [FailingPagesTest::KEPT_FILE] : [];
            $expected = ['console.log', ...$kept, 'page.html', 'screenshot.png', 'trace.zip', 'video.webm'];
            self::assertSame($expected, self::entries($directory), $test);
            self::assertStringStartsWith("\x89PNG", self::read($directory . '/screenshot.png'));
            self::assertStringContainsString('</html>', self::read($directory . '/page.html'));
            self::assertStringContainsString('[log] ' . FailingPagesTest::CONSOLE_LINE, self::read($directory . '/console.log'));
            self::assertStringStartsWith("\x1A\x45\xDF\xA3", self::read($directory . '/video.webm'), 'a WebM video');
            $trace = self::read($directory . '/trace.zip');
            self::assertStringStartsWith("PK\x03\x04", $trace, 'a ZIP archive');
            self::assertStringContainsString('trace.trace', $trace, 'with the entry of a Playwright trace');
        }
        self::assertSame(FailingPagesTest::KEPT_CONTENT, self::read($artifacts . '/FailingPagesTest/testAnAssertionOfPhpunitFails/' . FailingPagesTest::KEPT_FILE));
    }

    /**
     * Runs the fixture suite with its artifacts in $artifacts.
     *
     * @return array{int, string} the exit status and the output
     */
    private static function runFixtures(string $artifacts): array
    {
        $process = proc_open(
            [PHP_BINARY, 'vendor/bin/phpunit', '--configuration', 'tests/Fixture/Artifacts/phpunit.xml'],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            [...getenv(), 'E2E_ARTIFACTS' => $artifacts],
        );
        self::assertIsResource($process);
        $stdout = $pipes[1] ?? null;
        self::assertIsResource($stdout);
        $output = (string) stream_get_contents($stdout);
        fclose($stdout);

        return [proc_close($process), $output];
    }

    /**
     * @return list<string>
     */
    private static function entries(string $directory): array
    {
        $entries = scandir($directory);
        self::assertIsArray($entries, $directory);

        return array_values(array_diff($entries, ['.', '..']));
    }

    private static function read(string $file): string
    {
        $content = file_get_contents($file);
        self::assertIsString($content, $file);

        return $content;
    }
}
