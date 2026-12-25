<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Http;

use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Tenancy\Exception\TenantDeleting;
use GardenManager\Platform\Tenancy\Exception\TenantNotFound;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioning;
use GardenManager\Platform\Tenancy\Exception\TenantProvisioningFailed;
use GardenManager\Platform\Tenancy\Exception\TenantSuspended;
use GardenManager\Platform\Tenancy\Http\TenantStatusGate;
use GardenManager\Platform\Tenancy\Status\TenantStatus;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Platform\Tenancy\Tests\Fixture\FixedTenantStatuses;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantStatusGate::class)]
final class TenantStatusGateTest extends TestCase
{
    private TenantContext $context;
    private FixedTenantStatuses $statuses;
    private TenantStatusGate $gate;
    private Ulid $tenant;

    protected function setUp(): void
    {
        $this->context = new TenantContext();
        $this->statuses = new FixedTenantStatuses();
        $this->gate = new TenantStatusGate($this->context, $this->statuses);
        $this->tenant = new Ulid();
        $this->context->enter($this->tenant);
    }

    public function testAnActiveTenantPasses(): void
    {
        $this->statuses->set($this->tenant, TenantStatus::Active);
        $event = self::event();

        ($this->gate)($event);

        self::assertFalse($event->hasResponse());
    }

    /**
     * @return iterable<string, array{TenantStatus|null, class-string<ProblemException>, string, int}>
     */
    public static function refusals(): iterable
    {
        yield 'unknown' => [null, TenantNotFound::class, 'tenant-not-found', 404];
        yield 'provisioning' => [TenantStatus::Provisioning, TenantProvisioning::class, 'tenant-provisioning', 409];
        yield 'failed' => [TenantStatus::Failed, TenantProvisioningFailed::class, 'tenant-provisioning-failed', 409];
        yield 'suspended' => [TenantStatus::Suspended, TenantSuspended::class, 'tenant-suspended', 403];
        yield 'deleting' => [TenantStatus::Deleting, TenantDeleting::class, 'tenant-deleting', 410];
    }

    /**
     * @param class-string<ProblemException> $problem
     */
    #[DataProvider('refusals')]
    public function testEveryOtherStatusIsAProblemOfItsOwn(?TenantStatus $status, string $problem, string $type, int $code): void
    {
        $this->statuses->set($this->tenant, $status);

        try {
            ($this->gate)(self::event());
            self::fail('The gate let the request in.');
        } catch (ProblemException $exception) {
            self::assertInstanceOf($problem, $exception);
            self::assertSame([$type, $code], [$exception->type(), $exception->status()]);
            self::assertSame(['tenant_id' => $this->tenant->toString()], $exception->context());
        }
    }

    public function testATenantThatARequestEntersOtherwiseIsAdmittedByTheSameRule(): void
    {
        $this->statuses->set($this->tenant, TenantStatus::Active);
        $this->gate->admit($this->tenant);
        $this->statuses->set($this->tenant, TenantStatus::Suspended);

        $this->expectException(TenantSuspended::class);
        $this->gate->admit($this->tenant);
    }

    public function testATenantLessRequestPassesWithoutAQuestion(): void
    {
        $this->context->reset();
        $this->context->enterTenantLess('The route "me"', 'The user record belongs to no tenant.');
        $event = self::event();

        ($this->gate)($event);

        self::assertFalse($event->hasResponse());
    }

    public function testASubRequestIsLeftToItsMainRequest(): void
    {
        $event = self::event(HttpKernelInterface::SUB_REQUEST);

        ($this->gate)($event);

        self::assertFalse($event->hasResponse());
    }

    private static function event(int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $kernel = new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };

        return new RequestEvent($kernel, Request::create('/v1/tenants/x/probe'), $type);
    }
}
