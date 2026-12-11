<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Translation\Infrastructure\Lint;

use GardenManager\Web\Translation\Infrastructure\Lint\Finding;
use GardenManager\Web\Translation\Infrastructure\Lint\KeyScheme;
use GardenManager\Web\Translation\Infrastructure\Lint\TranslationLinter;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Extractor\ExtractorInterface;
use Twig\Environment;

/**
 * The linter on a project written for each test, and on the app itself, with the Twig environment and the
 * extractors of the app.
 */
#[CoversClass(TranslationLinter::class)]
#[CoversClass(KeyScheme::class)]
#[CoversClass(Finding::class)]
final class TranslationLinterTest extends KernelTestCase
{
    private const array CLEAN = [
        'src/Home/Infrastructure/HomeNavigation.php' => <<<'PHP'
            <?php
            use Symfony\Component\Translation\TranslatableMessage;

            return new TranslatableMessage('navigation.landing', domain: 'home');
            PHP,
        'src/DesignSystem/.gitkeep' => '',
        'templates/home/landing.html.twig' => <<<'TWIG'
            {% trans_default_domain 'home' for _self %}
            <h1>{{ 'landing.title'|trans }}</h1>
            <twig:ui:Button>{{ 'action.save'|trans(domain: 'common') }}</twig:ui:Button>
            <p>{{ 'landing.beds'|trans({count: beds}) }}</p>
            TWIG,
        'translations/home+intl-icu.en.yaml' => <<<'YAML'
            landing:
                title: Garden Manager
                beds: '{count, plural, =0 {No beds} one {# bed} other {# beds}}'
            navigation:
                landing: Home
            YAML,
        'translations/common+intl-icu.en.yaml' => <<<'YAML'
            action:
                save: Save
            YAML,
    ];

    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/gm-translation-linter-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->project);
        parent::tearDown();
    }

    public function testAProjectThatFollowsTheConventionsPasses(): void
    {
        self::assertSame([], $this->lint(self::CLEAN));
    }

    public function testTheShellTheLandingPageAndEveryOtherTemplateOfTheAppPass(): void
    {
        $projectDirectory = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($projectDirectory);

        self::assertSame([], array_map(strval(...), self::linter()->lint($projectDirectory)));
    }

    public function testALiteralSentenceInATemplateIsFoundWithItsFileAndLine(): void
    {
        self::assertSame(['templates/home/landing.html.twig:3: hard-coded text "Welcome back to your garden."'], $this->lint([
            'templates/home/landing.html.twig' => <<<'TWIG'
                {% trans_default_domain 'home' for _self %}
                <h1>{{ 'landing.title'|trans }}</h1>
                <p>Welcome back to your garden.</p>
                <p>{{ 'landing.beds'|trans({count: beds}) }}</p>
                <twig:ui:Button>{{ 'action.save'|trans(domain: 'common') }}</twig:ui:Button>
                TWIG,
        ]));
    }

    public function testAKeyMissingFromTheCatalogueIsFoundWhereItIsUsed(): void
    {
        self::assertSame([
            'src/Home/Infrastructure/HomeNavigation.php:4: the key "navigation.plants" is missing from translations/home+intl-icu.en.yaml',
            'templates/home/landing.html.twig:2: the key "landing.heading" is missing from translations/home+intl-icu.en.yaml',
            'translations/home+intl-icu.en.yaml: the key "landing.title" is not used',
            'translations/home+intl-icu.en.yaml: the key "navigation.landing" is not used',
        ], $this->lint([
            'src/Home/Infrastructure/HomeNavigation.php' => <<<'PHP'
                <?php
                use Symfony\Component\Translation\TranslatableMessage;

                return new TranslatableMessage('navigation.plants', domain: 'home');
                PHP,
            'templates/home/landing.html.twig' => <<<'TWIG'
                {% trans_default_domain 'home' for _self %}
                <h1>{{ 'landing.heading'|trans }}</h1>
                <twig:ui:Button>{{ 'action.save'|trans(domain: 'common') }}</twig:ui:Button>
                <p>{{ 'landing.beds'|trans({count: beds}) }}</p>
                TWIG,
        ]));
    }

    public function testAnUnusedKeyIsFound(): void
    {
        self::assertSame(['translations/common+intl-icu.en.yaml: the key "action.cancel" is not used'], $this->lint([
            'translations/common+intl-icu.en.yaml' => <<<'YAML'
                action:
                    save: Save
                    cancel: Cancel
                YAML,
        ]));
    }

    public function testASentenceOrAMalformedKeyIsRejected(): void
    {
        self::assertSame([
            'templates/home/landing.html.twig:2: the key "Welcome back" is a sentence, not a key of the form <object>.<element>[.<variant>]',
            'templates/home/landing.html.twig:3: the key "landing" has 1 segments instead of the two or three of <object>.<element>[.<variant>]',
            'translations/home+intl-icu.en.yaml: the key "Welcome back" is a sentence, not a key of the form <object>.<element>[.<variant>]',
            'translations/home+intl-icu.en.yaml: the key "landing.Title" is not of the form <object>.<element>[.<variant>] in lowercase snake_case',
            'translations/home+intl-icu.en.yaml: the key "landing.welcome_back_dear_gardener" reads like a sentence: a segment of it has more than three words',
        ], $this->lint([
            'templates/home/landing.html.twig' => <<<'TWIG'
                {% trans_default_domain 'home' for _self %}
                <h1>{{ 'Welcome back'|trans }}</h1>
                <h2>{{ 'landing'|trans }}</h2>
                <p>{{ 'landing.beds'|trans({count: beds}) }}</p>
                <twig:ui:Button>{{ 'action.save'|trans(domain: 'common') }}</twig:ui:Button>
                TWIG,
            'translations/home+intl-icu.en.yaml' => <<<'YAML'
                'Welcome back': Welcome back, gardener
                landing:
                    beds: '{count, plural, one {# bed} other {# beds}}'
                    Title: Garden Manager
                    welcome_back_dear_gardener: Welcome back, dear gardener
                navigation:
                    landing: Home
                YAML,
        ]));
    }

    public function testAKeyWithoutADomainOfTheAppIsFound(): void
    {
        self::assertSame([
            'src/Home/Infrastructure/HomeNavigation.php:4: the key "navigation.landing" has no domain: a template declares {% trans_default_domain \'<domain>\' for _self %}, and PHP code and t() pass the domain',
            'templates/home/landing.html.twig:1: the key "landing.title" has no domain: a template declares {% trans_default_domain \'<domain>\' for _self %}, and PHP code and t() pass the domain',
            'templates/home/landing.html.twig:2: the key "action.save" has the domain "garden", which is none of common, ui, design_system, home',
            'translations/common+intl-icu.en.yaml: the key "action.save" is not used',
            'translations/home+intl-icu.en.yaml: the key "landing.title" is not used',
            'translations/home+intl-icu.en.yaml: the key "landing.beds" is not used',
            'translations/home+intl-icu.en.yaml: the key "navigation.landing" is not used',
        ], $this->lint([
            'src/Home/Infrastructure/HomeNavigation.php' => <<<'PHP'
                <?php
                use Symfony\Component\Translation\TranslatableMessage;

                return new TranslatableMessage('navigation.landing');
                PHP,
            'templates/home/landing.html.twig' => <<<'TWIG'
                <h1>{{ 'landing.title'|trans }}</h1>
                <twig:ui:Button>{{ 'action.save'|trans(domain: 'garden') }}</twig:ui:Button>
                TWIG,
        ]));
    }

    public function testACatalogueIsAnIcuFileInEnglishOfADomainOfTheApp(): void
    {
        $findings = $this->lint([
            'translations/garden+intl-icu.en.yaml' => "bed:\n    name: Bed\n",
            'translations/home.en.yaml' => "landing:\n    title: Home\n",
            'translations/home/messages+intl-icu.en.yaml' => "landing:\n    title: Home\n",
            'translations/messages+intl-icu.en.yaml' => "landing:\n    title: Home\n",
            'translations/ui+intl-icu.en.yaml' => "dialog:\n    close: Close\n    close: Close\n",
        ]);

        self::assertCount(5, $findings);
        self::assertSame([
            'translations/garden+intl-icu.en.yaml: "garden" is none of the domains common, ui, design_system, home',
            'translations/home.en.yaml: is not a catalogue <domain>+intl-icu.en.yaml: the messages are in ICU MessageFormat and English, one file per domain',
            'translations/home/messages+intl-icu.en.yaml: is not a catalogue <domain>+intl-icu.en.yaml: the messages are in ICU MessageFormat and English, one file per domain',
            'translations/messages+intl-icu.en.yaml: "messages" is none of the domains common, ui, design_system, home',
        ], array_slice($findings, 0, 4));
        self::assertStringStartsWith('translations/ui+intl-icu.en.yaml: does not load: ', $findings[4]);
        self::assertStringContainsString('Duplicate key "close"', $findings[4]);
    }

    public function testAKeyBuiltAtRuntimeIsFound(): void
    {
        self::assertSame([
            'src/DesignSystem/Infrastructure/Flash.php:4: the key of TranslatableMessage is not a literal: write the key as a string',
            'templates/home/landing.html.twig:5: the translation key is a string the template builds: write the key as a literal or pass a translatable object',
        ], $this->lint([
            'src/DesignSystem/Infrastructure/Flash.php' => <<<'PHP'
                <?php
                use Symfony\Component\Translation\TranslatableMessage;

                return new TranslatableMessage('shell.flash.' . $type, domain: 'design_system');
                PHP,
            'templates/home/landing.html.twig' => <<<'TWIG'
                {% trans_default_domain 'home' for _self %}
                <h1>{{ 'landing.title'|trans }}</h1>
                <twig:ui:Button>{{ 'action.save'|trans(domain: 'common') }}</twig:ui:Button>
                <p>{{ 'landing.beds'|trans({count: beds}) }}</p>
                <p>{{ ('landing.' ~ part)|trans }}</p>
                TWIG,
        ]));
    }

    public function testAMessageThatIsEmptyOrThePlaceholderOfTheExtractCommandIsFound(): void
    {
        self::assertSame([
            'translations/common+intl-icu.en.yaml: the key "action.save" has no message, or only the placeholder of translation:extract',
            'translations/home+intl-icu.en.yaml: the key "landing.title" has no message, or only the placeholder of translation:extract',
            'translations/home+intl-icu.en.yaml: the key "navigation.landing" has no message, or only the placeholder of translation:extract',
        ], $this->lint([
            'translations/common+intl-icu.en.yaml' => "action:\n    save: ''\n",
            'translations/home+intl-icu.en.yaml' => "landing:\n    title: __landing.title\n    beds: '{count, plural, one {# bed} other {# beds}}'\nnavigation:\n    landing: navigation.landing\n",
        ]));
    }

    /**
     * Lints the clean project with $files written over it.
     *
     * @param array<string, string> $files
     *
     * @return list<string>
     */
    private function lint(array $files): array
    {
        $filesystem = new Filesystem();
        foreach ([...self::CLEAN, ...$files] as $path => $content) {
            $filesystem->dumpFile($this->project . '/' . $path, $content);
        }

        return array_map(strval(...), self::linter()->lint($this->project));
    }

    private static function linter(): TranslationLinter
    {
        $twig = self::getContainer()->get('twig');
        $extractor = self::getContainer()->get('translation.extractor');
        self::assertInstanceOf(Environment::class, $twig);
        self::assertInstanceOf(ExtractorInterface::class, $extractor);

        return new TranslationLinter($twig, $extractor);
    }
}
