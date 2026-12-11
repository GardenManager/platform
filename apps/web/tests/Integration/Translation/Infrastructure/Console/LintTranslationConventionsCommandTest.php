<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Translation\Infrastructure\Console;

use GardenManager\Web\Translation\Infrastructure\Console\LintTranslationConventionsCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Twig\Environment;

#[CoversClass(LintTranslationConventionsCommand::class)]
final class LintTranslationConventionsCommandTest extends KernelTestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/gm-lint-translations-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->project);
        parent::tearDown();
    }

    public function testTheAppFollowsTheConventions(): void
    {
        $command = new CommandTester(new Application(self::bootKernel())->find('lint:translation-conventions'));

        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertSame("The translations follow the conventions.\n", $command->getDisplay());
    }

    public function testABreachFailsTheCommandAndNamesTheFileAndTheLine(): void
    {
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->project . '/src/Home');
        $filesystem->dumpFile($this->project . '/templates/home/landing.html.twig', <<<'TWIG'
            {% trans_default_domain 'home' for _self %}
            <h1>{{ 'landing.title'|trans }}</h1>
            <p>The watering of <b>zone 2</b> starts at dawn.</p>
            TWIG);
        $filesystem->dumpFile($this->project . '/translations/home+intl-icu.en.yaml', "landing:\n    title: Garden Manager\n");
        $twig = self::getContainer()->get('twig');
        $extractor = self::getContainer()->get('translation.extractor');
        self::assertInstanceOf(Environment::class, $twig);
        self::assertInstanceOf(ExtractorInterface::class, $extractor);
        $command = new CommandTester(new LintTranslationConventionsCommand($twig, $extractor, $this->project));

        self::assertSame(Command::FAILURE, $command->execute([]));
        self::assertSame(<<<'OUTPUT'
            templates/home/landing.html.twig:3: hard-coded text "The watering of"
            templates/home/landing.html.twig:3: hard-coded text "zone 2"
            templates/home/landing.html.twig:3: hard-coded text "starts at dawn."
            3 breach(es) of the translation conventions

            OUTPUT, $command->getDisplay());
    }
}
