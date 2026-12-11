<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Translation\Infrastructure\Lint;

use GardenManager\Web\Translation\Infrastructure\Lint\Finding;
use GardenManager\Web\Translation\Infrastructure\Lint\PhpKeyChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(PhpKeyChecker::class)]
#[CoversClass(Finding::class)]
final class PhpKeyCheckerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/gm-php-key-checker-' . bin2hex(random_bytes(4)) . '.php';
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->file);
    }

    public function testLiteralKeysAndDomainsPass(): void
    {
        self::assertSame([], $this->check(<<<'PHP'
            <?php
            use Symfony\Component\Translation\TranslatableMessage;
            use function Symfony\Component\Translation\t;

            new TranslatableMessage('navigation.landing', domain: 'home');
            new TranslatableMessage('landing.signed_in_as', ['name' => $name], 'home');
            t('plant.name', domain: 'common');
            $translator->trans('plant.name', [], 'common');
            $this->translator->trans('plant.name', domain: 'common');
            $label->trans($translator);
            $label->trans($this->translator, 'en');
            $label?->trans($this->getTranslator());
            $label->trans($this->getTranslator());
            $label->trans(translator: $anyTranslator);
            $this->translator?->trans('plant.name', [], 'common');
            PHP));
    }

    public function testAKeyOrDomainThatIsNotALiteralIsFound(): void
    {
        self::assertSame([
            'src/Example.php:5: the key of TranslatableMessage is not a literal: write the key as a string',
            'src/Example.php:6: the key of TranslatableMessage is not a literal: write the key as a string',
            'src/Example.php:7: the domain of TranslatableMessage is not a literal: write the domain as a string',
            'src/Example.php:8: the key of t() is not a literal: write the key as a string',
            'src/Example.php:9: the arguments of TranslatableMessage are unpacked: write the key and the domain as literals',
            'src/Example.php:10: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
            'src/Example.php:11: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
            'src/Example.php:12: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
            'src/Example.php:14: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
            'src/Example.php:15: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
            'src/Example.php:16: the domain of trans() is not a literal: write the domain as a string',
            'src/Example.php:17: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
            'src/Example.php:18: the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage',
        ], $this->check(<<<'PHP'
            <?php
            use Symfony\Component\Translation\TranslatableMessage;
            use function Symfony\Component\Translation\t;

            new TranslatableMessage('flash.' . $type, domain: 'design_system');
            new TranslatableMessage($key, domain: 'home');
            new TranslatableMessage('navigation.landing', [], $domain);
            t(message: self::KEY, domain: 'common');
            new TranslatableMessage(...$arguments);
            $translator->trans('plant.' . $field, [], 'common');
            $translator->trans("plant.{$field}", [], 'common');
            $translator->trans($valid ? 'plant.valid' : 'plant.invalid', [], 'common');
            $key = 'landing.' . $part;
            $translator->trans($key, [], 'home');
            $this->translator->trans($message);
            $translator->trans('plant.name', [], $domain);
            $this->translator?->trans('landing.' . $part, [], 'home');
            $this->translator?->trans($key, [], 'home');
            PHP));
    }

    public function testAnotherClassOrFunctionOfTheSameNameIsNotChecked(): void
    {
        self::assertSame([], $this->check(<<<'PHP'
            <?php
            namespace Example;

            new TranslatableMessage($key);
            t($key);
            PHP));
    }

    public function testAFileThatDoesNotParseIsFound(): void
    {
        self::assertSame(['src/Example.php:2: does not parse: Syntax error, unexpected T_NEW'], $this->check("<?php\nnew new;\n"));
    }

    /**
     * @return list<string>
     */
    private function check(string $code): array
    {
        new Filesystem()->dumpFile($this->file, $code);
        $checker = new PhpKeyChecker();
        $checker->check($this->file, 'src/Example.php');

        return array_map(strval(...), $checker->findings());
    }
}
