<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Translation;

use GardenManager\Platform\Observability\Testing\CapturedLog;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The translator of the app: ICU messages with plurals and variables, one domain per catalogue, and a log record of
 * every missing translation in the test environment, which the tests of the pages look for.
 */
#[CoversNothing]
final class TranslatorTest extends KernelTestCase
{
    protected function setUp(): void
    {
        CapturedLog::clear();
    }

    public function testAnIcuPluralIsRenderedForNoneOneAndMany(): void
    {
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorInterface::class, $translator);

        self::assertSame('The valve stays closed.', $translator->trans('components.dialog.description', ['minutes' => 0], 'design_system'));
        self::assertSame('The valve opens for 1 minute.', $translator->trans('components.dialog.description', ['minutes' => 1], 'design_system'));
        self::assertSame('The valve opens for 5 minutes.', $translator->trans('components.dialog.description', ['minutes' => 5], 'design_system'));
    }

    public function testATemplateRendersTheMessagesOfItsDomain(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        self::assertSame('Home: Signed in as Alex / Close', $twig->createTemplate(<<<'TWIG'
            {%- trans_default_domain 'home' for _self -%}
            {{ 'navigation.landing'|trans }}: {{ 'landing.signed_in_as'|trans({name: 'Alex'}) }} / {{ t('dialog.close', domain: 'ui')|trans }}
            TWIG)->render());
        self::assertNotContains('Translation not found.', CapturedLog::messages());
    }

    public function testAMissingTranslationIsLogged(): void
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        self::assertSame('landing.missing', $twig->createTemplate("{%- trans_default_domain 'home' for _self -%}{{ 'landing.missing'|trans }}")->render());
        self::assertContains('Translation not found.', CapturedLog::messages('warning'));
    }
}
