<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Fixture;

use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Authorization\InMemoryPermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Messenger\CommandBus;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use GardenManager\Platform\Cqrs\Tests\Fixture\Handler\CountProbesHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\Handler\DescribeProbeHandler;
use GardenManager\Platform\Cqrs\Tests\Fixture\Handler\RecordProbeHandler;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

/**
 * A kernel with the bundles of bundles.php, the probe handlers, $handlers and $framework configuration,
 * and, when given, $checker as the permission checker.
 * The database is platform_test, reached as platform_app through PLATFORM_TEST_DATABASE_URL.
 */
final class TestKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    private const array PUBLIC = [
        CommandBus::class, QueryBus::class, InMemoryPermissionChecker::class, CurrentPrincipal::class,
        RecordingLogger::class, TransactionCounter::class,
    ];

    /**
     * @param class-string<PermissionChecker>|null $checker
     * @param array<string, mixed>                 $framework
     * @param list<class-string>                   $handlers
     */
    public function __construct(
        string $environment,
        private readonly ?string $checker = null,
        private readonly array $framework = [],
        private readonly array $handlers = [],
    ) {
        parent::__construct($environment, false);
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return sprintf('%s/var/qa/kernel/%s-%s', $this->getProjectDir(), $this->environment, hash('xxh128', serialize([$this->checker, $this->framework, $this->handlers])));
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir() . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (self::PUBLIC as $id) {
            if ($container->hasAlias($id)) {
                $container->getAlias($id)->setPublic(true);
            } elseif ($container->has($id)) {
                $container->findDefinition($id)->setPublic(true);
            }
        }
    }

    private function getBundlesPath(): string
    {
        return __DIR__ . '/bundles.php';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'platform-cqrs', 'test' => true]);
        if ([] !== $this->framework) {
            $container->extension('framework', $this->framework);
        }
        $container->extension('doctrine', [
            'dbal' => ['url' => '%env(PLATFORM_TEST_DATABASE_URL)%'],
            'orm' => [],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(RecordingLogger::class);
        $services->alias('logger', RecordingLogger::class);
        $services->set(TransactionCounter::class);
        $services->set(CountingMiddleware::class)->tag('doctrine.middleware');
        $services->set(RecordProbeHandler::class);
        $services->set(CountProbesHandler::class);
        $services->set(DescribeProbeHandler::class);
        foreach ($this->handlers as $handler) {
            $services->set($handler);
        }
        if (null !== $this->checker) {
            // The checkers of the bundle keep its definitions.
            if (!str_starts_with($this->checker, 'GardenManager\\Platform\\Cqrs\\Authorization\\')) {
                $services->set($this->checker);
            }
            $services->alias(PermissionChecker::class, $this->checker);
        }
    }
}
