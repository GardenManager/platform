<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Translation\Infrastructure\Lint;

use GardenManager\Web\Translation\Infrastructure\Lint\KeyScheme;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(KeyScheme::class)]
final class KeySchemeTest extends TestCase
{
    public function testTheDomainsAreCommonUiAndTheModulesInSnakeCase(): void
    {
        $source = sys_get_temp_dir() . '/gm-key-scheme-' . bin2hex(random_bytes(4));
        $filesystem = new Filesystem();
        $filesystem->mkdir([$source . '/DesignSystem', $source . '/Home']);
        $filesystem->touch($source . '/Kernel.php');
        try {
            self::assertSame(['common', 'ui', 'design_system', 'home'], KeyScheme::forModules($source)->domains);
        } finally {
            $filesystem->remove($source);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keys(): iterable
    {
        yield 'object and element' => ['plant.name'];
        yield 'with a variant' => ['member.invite.submit'];
        yield 'words joined by underscores' => ['landing.signed_in_as'];
        yield 'a number as a word' => ['zone.zone_2.label'];
    }

    #[DataProvider('keys')]
    public function testAKeyOfTheSchemePasses(string $key): void
    {
        self::assertNull(new KeyScheme(['common'])->keyProblem($key));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenKeys(): iterable
    {
        yield 'a finished sentence' => ['Sign in again', 'is a sentence, not a key'];
        yield 'a sentence with a dot' => ['The valve opens.', 'is a sentence, not a key'];
        yield 'one segment' => ['landing', 'has 1 segments instead of the two or three'];
        yield 'four segments' => ['components.field.email.placeholder', 'has 4 segments instead of the two or three'];
        yield 'a sentence in snake_case' => ['landing.welcome_back_dear_gardener', 'reads like a sentence'];
        yield 'capital letters' => ['Landing.Title', 'is not of the form <object>.<element>[.<variant>] in lowercase snake_case'];
        yield 'punctuation' => ['landing.title!', 'is not of the form'];
        yield 'an empty segment' => ['landing..title', 'is not of the form'];
        yield 'a hyphen' => ['landing.sign-in', 'is not of the form'];
        yield 'a trailing line break' => ["landing.title\n", 'is a sentence, not a key'];
    }

    #[DataProvider('brokenKeys')]
    public function testAKeyOutsideTheSchemeIsRejected(string $key, string $problem): void
    {
        self::assertStringContainsString($problem, (string) new KeyScheme(['common'])->keyProblem($key));
    }

    public function testAKeyHasADomainOfTheApp(): void
    {
        $scheme = new KeyScheme(['common', 'ui', 'home']);

        self::assertNull($scheme->domainProblem('home'));
        self::assertNull($scheme->domainProblem('common'));
        self::assertStringStartsWith('has no domain', (string) $scheme->domainProblem('messages'));
        self::assertSame('has the domain "garden", which is none of common, ui, home', $scheme->domainProblem('garden'));
    }
}
