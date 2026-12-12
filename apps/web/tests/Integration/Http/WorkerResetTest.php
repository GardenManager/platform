<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Http;

use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Twig\Profiler\Profile;

/**
 * A worker of FrankenPHP keeps its kernel from one request to the next. In debug mode, what Twig and the Twig
 * components record for a profiler, which web has not, must not pile up across the requests of a worker.
 */
#[CoversNothing]
final class WorkerResetTest extends WebTestCase
{
    private const string PAGE = 'https://app.gm.localtest.me/_components';

    public function testTheProfileOfTwigStartsAgainWithEachRequest(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();

        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $once = $this->renderedTemplates();
        $browser->request('GET', self::PAGE);
        $twice = $this->renderedTemplates();

        self::assertGreaterThan(100, $once);
        self::assertSame($once, $twice);
    }

    public function testTheTwigComponentsKeepNoLogForAProfiler(): void
    {
        self::bootKernel();

        self::assertFalse(self::getContainer()->has('ux.twig_component.component_logger_listener'));
    }

    private function renderedTemplates(): int
    {
        $profile = self::getContainer()->get('twig.profile');
        self::assertInstanceOf(Profile::class, $profile);

        return self::profiles($profile);
    }

    private static function profiles(Profile $profile): int
    {
        return array_sum(array_map(self::profiles(...), $profile->getProfiles())) + 1;
    }
}
