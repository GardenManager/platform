<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\Http;

use GardenManager\Platform\Tenancy\Exception\TenantNotAvailable;
use GardenManager\Platform\Tenancy\Http\TenantResolver;
use GardenManager\Platform\Tenancy\Routing\RouteClassifier;
use GardenManager\Platform\Tenancy\Routing\RouteTenancyTable;
use GardenManager\Platform\Tenancy\Routing\TenantRoutePrefix;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Platform\Tenancy\Tests\Fixture\ProbeController;
use GardenManager\Platform\Tenancy\Tests\Fixture\StaticRouter;
use GardenManager\Platform\Tenancy\Tests\Fixture\TenantLessController;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\ConfigCacheFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Uid\Ulid;

#[CoversClass(TenantResolver::class)]
final class TenantResolverTest extends TestCase
{
    private TenantContext $context;
    private TenantResolver $resolver;

    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/platform-tenancy-' . bin2hex(random_bytes(8));
        $routes = new RouteCollection();
        $routes->add('garden', new Route('/t/{tenant}/garden', ['_controller' => ProbeController::class . '::tenant']));
        $routes->add('home_landing', new Route('/', ['_controller' => TenantLessController::class]));
        $routes->add('gardens', new Route('/gardens', ['_controller' => ProbeController::class . '::tenant']));
        $prefix = new TenantRoutePrefix('/t/{tenant}');
        $table = new RouteTenancyTable(new StaticRouter($routes), new RouteClassifier($prefix), new ConfigCacheFactory(false), $this->cacheDir);
        $this->context = new TenantContext();
        $this->resolver = new TenantResolver($this->context, $table, $prefix);
    }

    protected function tearDown(): void
    {
        $file = $this->cacheDir . '/' . RouteTenancyTable::FILE;
        foreach ([$file, $file . '.meta'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        foreach ([dirname($file), $this->cacheDir] as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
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

    public function testTheRedirectOfATrailingSlashKeepsTheTenancyItsRouteDeclares(): void
    {
        $redirect = \Symfony\Component\Routing\Controller\RedirectController::class . '::urlRedirectAction';
        $tenant = new Ulid();

        ($this->resolver)($this->event('home_landing', ['path' => '/', 'permanent' => true], $redirect));
        self::assertNull($this->context->current());

        ($this->resolver)($this->event('home_landing', [], TenantLessController::class));
        self::assertNull($this->context->current());

        ($this->resolver)($this->event('garden', ['tenant' => (string) $tenant, 'path' => '/t/' . $tenant . '/garden', 'permanent' => true], $redirect));
        self::assertEquals($tenant, $this->context->tenantId());
    }

    public function testAnUnknownRouteFails(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('The route "unknown" is no route of the router.');

        ($this->resolver)($this->event('unknown', [], ProbeController::class . '::tenant'));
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
     * @param array<string, mixed> $parameters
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
