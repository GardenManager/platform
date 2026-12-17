<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Integration;

use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Tenancy\Status\InterimTenantStatuses;
use GardenManager\Platform\Tenancy\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Tenancy\Tests\Fixture\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * The prod container of a service whose source of the tenant statuses is InterimTenantStatuses, as that of audit.
 */
#[CoversClass(PlatformTenancyBundle::class)]
#[CoversClass(InterimTenantStatuses::class)]
final class InterimTenantStatusesTest extends TestCase
{
    private const string INTERIM = 'The interim tenant statuses took tenant {tenant} for active.';

    private ?TestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        unset($_SERVER[InterimTenantStatuses::SETTING]);
    }

    public function testTheProdContainerKnowsNoTenantByDefault(): void
    {
        $kernel = $this->boot();
        $tenant = new Ulid();

        $failure = null;
        try {
            $kernel->handle(Request::create('/v1/tenants/' . $tenant . '/probe'), catch: false);
        } catch (Throwable $thrown) {
            $failure = $thrown;
        }

        self::assertInstanceOf(TenantNotFound::class, $failure, 'The gate let an unknown tenant in.');
        self::assertNotContains(self::INTERIM, array_column($this->logger($kernel)->records, 1));
    }

    public function testTheProdContainerTakesEveryTenantForActiveAndSaysSoWhenItsSettingIsOn(): void
    {
        $_SERVER[InterimTenantStatuses::SETTING] = 'true';
        $kernel = $this->boot();
        $tenant = new Ulid();

        $response = $kernel->handle(Request::create('/v1/tenants/' . $tenant . '/probe'));

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame('tenant ' . $tenant, $response->getContent());
        self::assertContains(
            [LogLevel::WARNING, self::INTERIM, ['tenant' => $tenant->toString()]],
            $this->logger($kernel)->records,
        );
    }

    private function boot(): TestKernel
    {
        $this->kernel = new TestKernel('prod', InterimTenantStatuses::class);
        $this->kernel->boot();

        return $this->kernel;
    }

    private function logger(TestKernel $kernel): RecordingLogger
    {
        $logger = $kernel->getContainer()->get('logger');
        self::assertInstanceOf(RecordingLogger::class, $logger);

        return $logger;
    }
}
