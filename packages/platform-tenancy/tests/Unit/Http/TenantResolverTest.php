<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Http;

use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Platform\Tenancy\Tests\Fixture\ProbeController;
use GardenManager\Platform\Tenancy\Tests\Fixture\TenantLessController;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantResolver::class)]
final class TenantResolverTest extends TestCase
{
    private TenantContext $context;
    private TenantResolver $resolver;

    protected function setUp(): void
    {
        $this->context = new TenantContext();
        $this->resolver = new TenantResolver($this->context, new RouteClassifier(new TenantRoutePrefix('/t/{tenant}')));
    }

    public function testEntersTheTenantOfATenantScopedRoute(): void
    {
        $tenant = new Ulid();

        ($this->resolver)($this->event('garden', ['tenant' => (string) $tenant], ProbeController::class . '::tenant'));

        self::assertEquals($tenant, $this->context->tenantId());
    }

    public function testMarksATenantLessRouteAfterForgettingTheTenantOfTheRequestBefore(): void
    {
        $this->context->enter(new Ulid());

        ($this->resolver)($this->event('home_landing', [], TenantLessController::class));

        $this->expectException(TenantNotAvailable::class);
        $this->expectExceptionMessageIsOrContains('The route "home_landing" is tenant-less, so there is no tenant to read (The probe of a tenant-less class.).');
        $this->context->tenantId();
    }

    public function testAMalformedTenantIsNotFoundAndLeavesNoTenant(): void
    {
        $this->context->enter(new Ulid());

        try {
            ($this->resolver)($this->event('garden', ['tenant' => 'garden'], ProbeController::class . '::tenant'));
            self::fail('A malformed tenant was entered.');
        } catch (NotFoundHttpException $exception) {
            self::assertSame('The tenant in the URL is no ULID.', $exception->getMessage());
        }

        self::assertNull($this->context->current());
    }

    public function testAnUnclassifiedRouteFailsAndLeavesNoTenant(): void
    {
        $this->context->enter(new Ulid());

        try {
            ($this->resolver)($this->event('gardens', [], ProbeController::class . '::tenant'));
            self::fail('An unclassified route was served.');
        } catch (LogicException $exception) {
            self::assertSame('The route "gardens" is neither under the tenant prefix /t/{tenant} nor declared #[TenantLess].', $exception->getMessage());
        }

        self::assertNull($this->context->current());
    }

    public function testASubRequestKeepsTheTenantOfTheMainRequest(): void
    {
        $tenant = new Ulid();
        $this->context->enter($tenant);

        ($this->resolver)($this->event('home_landing', [], TenantLessController::class, HttpKernelInterface::SUB_REQUEST));

        self::assertSame($tenant, $this->context->tenantId());
    }

    public function testARequestWithoutARouteResolvesNoTenant(): void
    {
        $this->context->enter(new Ulid());

        ($this->resolver)(new RequestEvent(self::kernel(), Request::create('/'), HttpKernelInterface::MAIN_REQUEST));

        self::assertNull($this->context->current());
        $this->expectExceptionMessageIsOrContains('No tenant was resolved');
        $this->context->tenantId();
    }

    /**
     * @param array<string, string> $parameters
     */
    private function event(string $route, array $parameters, string $controller, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent
    {
        $request = Request::create('/');
        $request->attributes->add([...$parameters, '_route' => $route, '_controller' => $controller, '_route_params' => $parameters]);

        return new RequestEvent(self::kernel(), $request, $type);
    }

    private static function kernel(): HttpKernelInterface
    {
        return new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
    }
}
