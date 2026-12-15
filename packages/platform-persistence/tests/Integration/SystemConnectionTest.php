<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use GardenManager\Platform\Persistence\DependencyInjection\SystemConnectionPass;
use GardenManager\Platform\Persistence\Exception\SystemConnectionInRequestHandler;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\System\SystemConnectionFactory;
use GardenManager\Platform\Persistence\TenantTransaction;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ActionWithEventDispatcher;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ActionWithSystemConnection;
use GardenManager\Platform\Persistence\Tests\Fixture\System\CommandHandlerWithSystemRepository;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ControllerWithSystemClosure;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ControllerWithSystemConnection;
use GardenManager\Platform\Persistence\Tests\Fixture\System\CrossTenantCommand;
use GardenManager\Platform\Persistence\Tests\Fixture\System\CrossTenantListener;
use GardenManager\Platform\Persistence\Tests\Fixture\System\HandlerWithEventDispatcher;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ProcessorSubscribingToSystemConnection;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ProcessorWithSystemConnection;
use GardenManager\Platform\Persistence\Tests\Fixture\System\ProviderWithSystemLocator;
use GardenManager\Platform\Persistence\Tests\Fixture\System\SystemRepository;
use GardenManager\Platform\Persistence\Tests\Fixture\TestKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The roles of the two connections, and the architecture rule that keeps the system connection from request handlers.
 */
#[CoversClass(SystemConnectionPass::class)]
#[CoversClass(SystemConnectionFactory::class)]
#[CoversClass(SystemConnectionInRequestHandler::class)]
final class SystemConnectionTest extends TestCase
{
    private const string BYPASS_RLS = 'SELECT rolbypassrls FROM pg_roles WHERE rolname = current_user';

    private ?TestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
    }

    public function testTheAppRoleOfTheTenantConnectionLacksBypassRlsAndTheSystemRoleHasIt(): void
    {
        $container = $this->boot(new TestKernel([CrossTenantCommand::class => ['console.command' => ['command' => 'probe:cross-tenant']]], system: true));
        $transaction = $container->get(TenantTransaction::class);
        self::assertInstanceOf(TenantTransaction::class, $transaction);
        $tenant = $container->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $tenant);
        $system = $container->get(SystemConnection::class);
        self::assertInstanceOf(SystemConnection::class, $system);

        self::assertSame(['platform_app', false], $transaction->run(static fn(): array => [$tenant->fetchOne('SELECT current_user'), $tenant->fetchOne(self::BYPASS_RLS)]));
        self::assertSame(['platform_system', true], [$system->fetchOne('SELECT current_user'), $system->fetchOne(self::BYPASS_RLS)]);
    }

    public function testTheSystemConnectionIsNoneOfDoctrinesConnections(): void
    {
        $container = $this->boot(new TestKernel(system: true));
        $doctrine = $container->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $doctrine);

        self::assertSame(['default'], array_keys($doctrine->getConnectionNames()));
    }

    public function testACrossTenantCommandMayUseTheSystemConnection(): void
    {
        $container = $this->boot(new TestKernel([CrossTenantCommand::class => ['console.command' => ['command' => 'probe:cross-tenant']]], system: true));

        self::assertTrue($container->has(SystemConnection::class));
    }

    /**
     * @return iterable<string, array{array<class-string, array<string, array<string, mixed>>>, string}>
     */
    public static function requestHandlers(): iterable
    {
        yield 'a controller' => [
            [ControllerWithSystemConnection::class => ['controller.service_arguments' => []]],
            sprintf('The request handler "%s" reaches the system connection, which bypasses row-level security and is reserved for cross-tenant jobs: %1$s -> %s.', ControllerWithSystemConnection::class, SystemConnection::class),
        ];
        yield 'an argument of a controller action' => [
            [ActionWithSystemConnection::class => ['controller.service_arguments' => []]],
            sprintf('An argument of the controller action "%s::__invoke" reaches the system connection', ActionWithSystemConnection::class),
        ];
        yield 'a command handler through a repository' => [
            [
                SystemRepository::class => [],
                CommandHandlerWithSystemRepository::class => ['messenger.message_handler' => ['bus' => 'command.bus']],
            ],
            sprintf('%s -> %s -> %s.', CommandHandlerWithSystemRepository::class, SystemRepository::class, SystemConnection::class),
        ];
        yield 'an API Platform processor through a repository' => [
            [
                SystemRepository::class => [],
                ProcessorWithSystemConnection::class => ['api_platform.state_processor' => []],
            ],
            sprintf('The request handler "%s" reaches the system connection', ProcessorWithSystemConnection::class),
        ];
        yield 'an API Platform provider through a repository' => [
            [
                SystemRepository::class => [],
                ProcessorWithSystemConnection::class => ['api_platform.state_provider' => []],
            ],
            sprintf('The request handler "%s" reaches the system connection', ProcessorWithSystemConnection::class),
        ];
        yield 'a query handler through a repository' => [
            [
                SystemRepository::class => [],
                CommandHandlerWithSystemRepository::class => ['messenger.message_handler' => ['bus' => 'query.bus']],
            ],
            sprintf('The request handler "%s" reaches the system connection', CommandHandlerWithSystemRepository::class),
        ];
        yield 'a message handler on every bus through a repository' => [
            [
                SystemRepository::class => [],
                CommandHandlerWithSystemRepository::class => ['messenger.message_handler' => []],
            ],
            sprintf('The request handler "%s" reaches the system connection', CommandHandlerWithSystemRepository::class),
        ];
        yield 'a handler of consumed events through a repository' => [
            [
                SystemRepository::class => [],
                CommandHandlerWithSystemRepository::class => ['platform_messaging.event_handler' => ['type' => 'audit.sample.recorded.v1']],
            ],
            sprintf('The event handler "%s" reaches the system connection', CommandHandlerWithSystemRepository::class),
        ];
        yield 'a controller through a service closure' => [
            [ControllerWithSystemClosure::class => ['controller.service_arguments' => []]],
            sprintf('The request handler "%s" reaches the system connection', ControllerWithSystemClosure::class),
        ];
        yield 'an API Platform provider through a service locator' => [
            [ProviderWithSystemLocator::class => ['api_platform.state_provider' => []]],
            sprintf('The request handler "%s" reaches the system connection', ProviderWithSystemLocator::class),
        ];
        yield 'an API Platform processor through the locator of a service subscriber' => [
            [ProcessorSubscribingToSystemConnection::class => ['api_platform.state_processor' => [], 'container.service_subscriber' => []]],
            sprintf('The request handler "%s" reaches the system connection', ProcessorSubscribingToSystemConnection::class),
        ];
    }

    /**
     * @param array<class-string, array<string, array<string, mixed>>> $services
     */
    #[DataProvider('requestHandlers')]
    public function testTheContainerOfARequestHandlerThatReachesTheSystemConnectionDoesNotBuild(array $services, string $message): void
    {
        $this->expectException(SystemConnectionInRequestHandler::class);
        $this->expectExceptionMessageIsOrContains($message);

        $this->boot(new TestKernel($services, system: true));
    }

    /**
     * @return iterable<string, array{array<class-string, array<string, array<string, mixed>>>}>
     */
    public static function handlersThatDispatchEvents(): iterable
    {
        yield 'a command handler' => [[HandlerWithEventDispatcher::class => ['messenger.message_handler' => ['bus' => 'command.bus']]]];
        yield 'a controller action' => [[ActionWithEventDispatcher::class => ['controller.service_arguments' => []]]];
    }

    /**
     * @param array<class-string, array<string, array<string, mixed>>> $handler
     */
    #[DataProvider('handlersThatDispatchEvents')]
    public function testAHandlerThatDispatchesEventsToACrossTenantListenerBuilds(array $handler): void
    {
        $container = $this->boot(new TestKernel(
            [CrossTenantListener::class => ['kernel.event_listener' => ['event' => 'console.command']]] + $handler,
            system: true,
        ));

        self::assertTrue($container->has(SystemConnection::class));
    }

    public function testAHandlerOfAnotherBusMayUseTheSystemConnection(): void
    {
        $container = $this->boot(new TestKernel([
            SystemRepository::class => [],
            CommandHandlerWithSystemRepository::class => ['messenger.message_handler' => ['bus' => 'scheduler.bus']],
        ], system: true));

        self::assertTrue($container->has(SystemConnection::class));
    }

    private function boot(TestKernel $kernel): ContainerInterface
    {
        $this->kernel = $kernel;
        $kernel->boot();

        return $kernel->getContainer();
    }
}
