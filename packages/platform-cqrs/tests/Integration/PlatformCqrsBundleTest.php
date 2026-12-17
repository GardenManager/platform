<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Integration;

use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\DenyingPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\DevelopmentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\InterimPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Cqrs\PlatformCqrsBundle;
use GardenManager\Platform\Cqrs\Tests\Fixture\AllowingChecker;
use GardenManager\Platform\Cqrs\Tests\Fixture\Handler\UnboundProbeHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\DescribeProbeQuery;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\RecordingLogger;
use GardenManager\Platform\Cqrs\Tests\Fixture\TestKernel;
use GardenManager\Platform\Cqrs\Tests\Fixture\TransactionCounter;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Messenger\Exception\ValidationFailedException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(PlatformCqrsBundle::class)]
final class PlatformCqrsBundleTest extends TestCase
{
    private ?TestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
    }

    public function testTheStubAnswersByDefaultAndLogsAWarning(): void
    {
        $container = $this->boot('test');
        $tenant = new Ulid();

        $answer = $this->get($container, QueryBus::class)->ask(new DescribeProbeQuery(Principal::service('audit'), $tenant));

        self::assertSame('probe of ' . $tenant, $answer);
        self::assertSame(LogLevel::WARNING, $this->get($container, RecordingLogger::class)->records[0]['level'] ?? null);
    }

    public function testSwappingTheCheckerTakesOnlyAnAlias(): void
    {
        $container = $this->boot('test', InMemoryPermissionChecker::class);
        $tenant = new Ulid();
        $query = new DescribeProbeQuery(Principal::service('audit'), $tenant);

        self::assertInstanceOf(PermissionDenied::class, $this->failure(fn(): mixed => $this->get($container, QueryBus::class)->ask($query)));

        $this->get($container, InMemoryPermissionChecker::class)
            ->grant($query->principal, 'can_view_probe', new ObjectReference('tenant', $tenant));
        self::assertSame('probe of ' . $tenant, $this->get($container, QueryBus::class)->ask($query));
    }

    public function testTheCommandBusChecksThePermissionBeforeValidating(): void
    {
        $container = $this->boot('test', InMemoryPermissionChecker::class);
        $invalid = new RecordProbeCommand(Principal::service('identity'), new Ulid(), '');

        self::assertInstanceOf(PermissionDenied::class, $this->failure(fn() => $this->get($container, CommandBus::class)->dispatch($invalid)));
        self::assertSame(0, $this->get($container, TransactionCounter::class)->begun);
    }

    public function testTheCommandBusValidatesBeforeOpeningATransaction(): void
    {
        $container = $this->boot('test', InMemoryPermissionChecker::class);
        $invalid = new RecordProbeCommand(Principal::user(Uuid::v4()), new Ulid(), '');
        $this->get($container, InMemoryPermissionChecker::class)
            ->grant($invalid->principal, 'can_record_probe', new ObjectReference('tenant', $invalid->tenantId));

        self::assertInstanceOf(ValidationFailedException::class, $this->failure(fn() => $this->get($container, CommandBus::class)->dispatch($invalid)));
        self::assertSame(0, $this->get($container, TransactionCounter::class)->begun);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function releaseEnvironments(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'staging' => ['staging'];
    }

    #[DataProvider('releaseEnvironments')]
    public function testOutsideDevelopmentTheContainerNeedsAnExplicitChecker(string $environment): void
    {
        $this->expectExceptionMessageIsOrContains(PermissionChecker::class);
        $this->boot($environment);
    }

    public function testAnApplicationsMiddlewareListMustKeepTheBundlesChain(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('command.bus');
        $this->boot('test', null, ['messenger' => ['buses' => ['command.bus' => ['middleware' => ['doctrine_close_connection']]]]]);
    }

    public function testAQueryHandlerWithoutABusIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(DescribeProbeQuery::class);
        $this->boot('test', null, [], [UnboundProbeHandler::class]);
    }

    public function testTheDevelopmentEnvironmentsActAsTheDevelopmentPrincipal(): void
    {
        $principal = $this->get($this->boot('test'), CurrentPrincipal::class)->get();

        self::assertTrue($principal->equals(Principal::user(Uuid::fromString(DevelopmentPrincipal::ID))));
    }

    public function testTheProdContainerWithTheDenyingCheckerDeniesEveryPermission(): void
    {
        $container = $this->boot('prod', DenyingPermissionChecker::class);

        self::assertFalse($container->has(CurrentPrincipal::class));
        $denied = $this->failure(fn(): mixed => $this->get($container, QueryBus::class)
            ->ask(new DescribeProbeQuery(Principal::service('audit'), new Ulid())));
        self::assertInstanceOf(PermissionDenied::class, $denied);
        self::assertSame(403, $denied->status());
    }

    public function testTheProdContainerWithTheInterimCheckerDeniesEveryPermissionByDefault(): void
    {
        $container = $this->boot('prod', InterimPermissionChecker::class);

        $denied = $this->failure(fn(): mixed => $this->get($container, QueryBus::class)
            ->ask(new DescribeProbeQuery(Principal::service('audit'), new Ulid())));
        self::assertInstanceOf(PermissionDenied::class, $denied);
    }

    public function testTheProdContainerWithTheInterimCheckerAllowsAndLogsEveryPermissionWhenItsSettingIsOn(): void
    {
        $tenant = new Ulid();
        $_SERVER[InterimPermissionChecker::SETTING] = 'true';
        try {
            $container = $this->boot('prod', InterimPermissionChecker::class);
            $answer = $this->get($container, QueryBus::class)->ask(new DescribeProbeQuery(Principal::service('audit'), $tenant));
        } finally {
            unset($_SERVER[InterimPermissionChecker::SETTING]);
        }

        self::assertSame('probe of ' . $tenant, $answer);
        self::assertContains(
            ['level' => LogLevel::WARNING, 'message' => 'The interim permission checker allowed {permission} on {object} for {principal}.'],
            array_map(
                static fn(array $record): array => ['level' => $record['level'], 'message' => $record['message']],
                $this->get($container, RecordingLogger::class)->records,
            ),
        );
    }

    public function testTheProdContainerAcceptsAnotherChecker(): void
    {
        $tenant = new Ulid();

        $answer = $this->get($this->boot('prod', AllowingChecker::class), QueryBus::class)
            ->ask(new DescribeProbeQuery(Principal::service('audit'), $tenant));

        self::assertSame('probe of ' . $tenant, $answer);
    }

    /**
     * @param class-string<PermissionChecker>|null $checker
     * @param array<string, mixed>                 $framework
     * @param list<class-string>                   $handlers
     */
    private function boot(string $environment, ?string $checker = null, array $framework = [], array $handlers = []): ContainerInterface
    {
        $this->kernel = new TestKernel($environment, $checker, $framework, $handlers);
        $this->kernel->boot();

        return $this->kernel->getContainer();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function get(ContainerInterface $container, string $id): object
    {
        $service = $container->get($id);
        self::assertInstanceOf($id, $service);

        return $service;
    }

    private function failure(callable $action): Throwable
    {
        try {
            $action();
        } catch (Throwable $exception) {
            return $exception;
        }
        self::fail('Nothing was thrown.');
    }
}
