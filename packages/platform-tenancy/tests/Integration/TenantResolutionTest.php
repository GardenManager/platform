<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Integration;

use GardenManager\Platform\Tenancy\Exception\TenantAccessRevoked;
use GardenManager\Platform\Tenancy\Exception\TenantDeleting;
use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioning;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioningFailed;
use GardenManager\Platform\Tenancy\Exception\TenantSuspended;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\PlatformTenancyBundle;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Platform\Tenancy\Tests\Fixture\FixedMemberTenantStatuses;
use GardenManager\Platform\Tenancy\Tests\Fixture\FixedTenantMembership;
use GardenManager\Platform\Tenancy\Tests\Fixture\FixedTenantStatuses;
use GardenManager\Platform\Tenancy\Tests\Fixture\TestKernel;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * The requests of one kernel, as a worker of FrankenPHP handles them one after the other.
 */
#[CoversClass(PlatformTenancyBundle::class)]
#[CoversClass(TenantResolver::class)]
#[CoversClass(TenantStatusGate::class)]
final class TenantResolutionTest extends TestCase
{
    private TestKernel $kernel;

    protected function setUp(): void
    {
        $this->kernel = new TestKernel();
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
    }

    public function testATenantScopedRouteExposesTheTenantOfTheUrl(): void
    {
        $tenant = new Ulid();

        self::assertSame('tenant ' . $tenant, $this->content('/v1/tenants/' . $tenant . '/probe'));
        self::assertEquals($tenant, $this->context()->current());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedTenants(): iterable
    {
        yield 'not a ULID' => ['garden'];
        yield 'too long' => [new Ulid() . '0'];
        yield 'beyond the largest ULID' => ['8' . substr((string) new Ulid(), 1)];
        yield 'lowercase' => [strtolower((string) new Ulid())];
        yield 'RFC 4122' => [new Ulid()->toRfc4122()];
    }

    #[DataProvider('malformedTenants')]
    public function testAMalformedTenantIsNotFound(string $tenant): void
    {
        $response = $this->handle('/v1/tenants/' . $tenant . '/probe');

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
        self::assertInstanceOf(NotFoundHttpException::class, $this->failure('/v1/tenants/' . $tenant . '/probe'));
        self::assertNull($this->context()->current());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tenantLessRoutes(): iterable
    {
        yield 'the method' => ['/v1/probe', 'The route "tenant_less_method" is tenant-less, so there is no tenant to read (The probe of a tenant-less method.).'];
        yield 'the name' => ['/v1/listed', 'The route "listed" is tenant-less, so there is no tenant to read (The probe of a listed route.).'];
    }

    #[DataProvider('tenantLessRoutes')]
    public function testReadingTheTenantOnATenantLessRouteThrowsTheDedicatedException(string $path, string $message): void
    {
        self::assertSame(TenantNotAvailable::class . ': ' . $message, $this->content($path));
    }

    public function testAClassMarkedTenantLessServesItsRoute(): void
    {
        self::assertSame('tenant-less', $this->content('/v1/tenant-less'));
    }

    public function testTheRedirectOfATrailingSlashLeavesTheTenancyOfItsRouteAlone(): void
    {
        $tenant = new Ulid();

        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $this->handle('/v1/tenant-less/')->getStatusCode());
        self::assertSame('tenant-less', $this->content('/v1/tenant-less'));
        self::assertSame(Response::HTTP_MOVED_PERMANENTLY, $this->handle('/v1/tenants/' . $tenant . '/probe/')->getStatusCode());
        self::assertEquals($tenant, $this->context()->current());
        self::assertSame(Response::HTTP_NOT_FOUND, $this->handle('/v1/tenants/garden/probe/')->getStatusCode());
    }

    public function testAnUnclassifiedRouteFails(): void
    {
        $failure = $this->failure('/v1/unclassified');

        self::assertInstanceOf(LogicException::class, $failure);
        self::assertSame('The route "unclassified" is neither under the tenant prefix /v1/tenants/{tenantId} nor declared #[TenantLess].', $failure->getMessage());
        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $this->handle('/v1/unclassified')->getStatusCode());
    }

    public function testTheSecondRequestOfAWorkerNeverSeesTheTenantOfTheFirst(): void
    {
        $first = new Ulid();
        $second = new Ulid();
        $context = $this->context();

        self::assertSame('tenant ' . $first, $this->content('/v1/tenants/' . $first . '/probe'));
        self::assertSame('tenant ' . $second, $this->content('/v1/tenants/' . $second . '/probe'));
        self::assertStringStartsWith(TenantNotAvailable::class . ': The route "tenant_less_method"', $this->content('/v1/probe'));
        self::assertSame(Response::HTTP_NOT_FOUND, $this->handle('/v1/tenants/garden/probe')->getStatusCode());
        self::assertNull($context->current());
        self::assertSame($context, $this->context(), 'One container served every request.');
    }

    public function testTheGateRefusesATenantThatIsNotActiveAfterTheResolverEnteredIt(): void
    {
        $suspended = new Ulid();
        $statuses = $this->kernel->getContainer()->get(FixedTenantStatuses::class);
        self::assertInstanceOf(FixedTenantStatuses::class, $statuses);
        $statuses->set($suspended, TenantStatus::Suspended);

        $failure = $this->failure('/v1/tenants/' . $suspended . '/probe');

        self::assertInstanceOf(TenantSuspended::class, $failure);
        self::assertEquals($suspended, $this->context()->current());
        self::assertSame('tenant-less', $this->content('/v1/tenant-less'));
    }

    public function testTheMembershipGateRefusesATenantBeforeTheStatusGateAsksForIt(): void
    {
        $tenant = new Ulid();
        $membership = $this->kernel->getContainer()->get(FixedTenantMembership::class);
        $statuses = $this->kernel->getContainer()->get(FixedTenantStatuses::class);
        self::assertInstanceOf(FixedTenantMembership::class, $membership);
        self::assertInstanceOf(FixedTenantStatuses::class, $statuses);
        $membership->refuse($tenant);
        $statuses->set($tenant, TenantStatus::Suspended);

        $failure = $this->failure('/v1/tenants/' . $tenant . '/probe');

        self::assertInstanceOf(TenantAccessRevoked::class, $failure);
        self::assertSame('tenant-less', $this->content('/v1/tenant-less'));
        self::assertSame([$tenant->toString()], $membership->asked);
    }

    /**
     * @return iterable<string, array{TenantStatus, class-string<Throwable>}>
     */
    public static function refusedMembers(): iterable
    {
        yield 'provisioning' => [TenantStatus::Provisioning, TenantProvisioning::class];
        yield 'failed' => [TenantStatus::Failed, TenantProvisioningFailed::class];
        yield 'suspended' => [TenantStatus::Suspended, TenantSuspended::class];
        yield 'deleting' => [TenantStatus::Deleting, TenantDeleting::class];
        yield 'active, whose access is not written yet' => [TenantStatus::Active, TenantAccessRevoked::class];
    }

    /**
     * @param class-string<Throwable> $problem
     */
    #[DataProvider('refusedMembers')]
    public function testAMemberWhomTheMembershipGateRefusesLearnsTheStatusOfTheTenant(TenantStatus $status, string $problem): void
    {
        $tenant = new Ulid();
        $membership = $this->kernel->getContainer()->get(FixedTenantMembership::class);
        $statuses = $this->kernel->getContainer()->get(FixedMemberTenantStatuses::class);
        self::assertInstanceOf(FixedTenantMembership::class, $membership);
        self::assertInstanceOf(FixedMemberTenantStatuses::class, $statuses);
        $membership->refuse($tenant);
        $statuses->set($tenant, $status);

        self::assertInstanceOf($problem, $this->failure('/v1/tenants/' . $tenant . '/probe'));
    }

    public function testTheServicesResetterEmptiesTheContextAfterARequest(): void
    {
        $tenant = new Ulid();
        $this->content('/v1/tenants/' . $tenant . '/probe');
        self::assertEquals($tenant, $this->context()->current());

        $resetter = $this->kernel->getContainer()->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();

        self::assertNull($this->context()->current());
        self::assertInstanceOf(TenantNotAvailable::class, self::thrown(fn(): Ulid => $this->context()->tenantId()));
    }

    private function context(): TenantContext
    {
        $context = $this->kernel->getContainer()->get(TenantContext::class);
        self::assertInstanceOf(TenantContext::class, $context);

        return $context;
    }

    private function content(string $path): string
    {
        $response = $this->handle($path);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        return (string) $response->getContent();
    }

    private function handle(string $path): Response
    {
        $request = Request::create($path);
        $response = $this->kernel->handle($request);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    private function failure(string $path): ?Throwable
    {
        return self::thrown(fn(): Response => $this->kernel->handle(Request::create($path), catch: false));
    }

    private static function thrown(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }
}
