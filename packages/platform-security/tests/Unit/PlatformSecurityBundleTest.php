<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit;

use GardenManager\Platform\Security\AccessToken\ApiUserProvider;
use GardenManager\Platform\Security\AccessToken\ConfiguredAccessTokenHandler;
use GardenManager\Platform\Security\Http\BearerChallenge;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use GardenManager\Platform\Security\PlatformSecurityBundle;
use GardenManager\Platform\Security\PrincipalIdFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

#[CoversClass(PlatformSecurityBundle::class)]
final class PlatformSecurityBundleTest extends TestCase
{
    public function testReadsTheSettingsOfAdr020AndTheCellNamespaceFromTheEnvironment(): void
    {
        $container = $this->load();

        self::assertSame(['%env(CELL_NAMESPACE)%'], $container->getDefinition(PrincipalIdFactory::class)->getArguments());
        $settings = $container->getDefinition(OidcSettings::class);
        self::assertSame([OidcSettings::class, 'fromEnvironment'], $settings->getFactory());
        self::assertSame([
            '%env(OIDC_DISCOVERY_URL)%',
            '%env(OIDC_ISSUER)%',
            '%env(OIDC_AUDIENCES)%',
            '%env(OIDC_SUBJECT_CLAIM)%',
            '%env(OIDC_ACCESS_TOKEN_HANDLER)%',
        ], $settings->getArguments());
    }

    public function testTheTokenHandlerIsResetBetweenRequestsAndUsesTheDiscoveryCacheOfSecurity(): void
    {
        $handler = $this->load()->getDefinition(ConfiguredAccessTokenHandler::class);

        self::assertSame([['method' => 'reset']], $handler->getTag('kernel.reset'));
        $arguments = array_map(static fn(mixed $argument): string => $argument instanceof Reference ? (string) $argument : '', $handler->getArguments());
        self::assertSame([OidcSettings::class, 'http_client', 'cache.security.discovery', 'clock', 'logger'], $arguments);
    }

    public function testRegistersTheUserProviderAndTheChallenge(): void
    {
        $container = $this->load();

        self::assertSame(['%env(CELL_NAMESPACE)%'], $container->getDefinition(PrincipalIdFactory::class)->getArguments());
        self::assertEquals([new Reference(PrincipalIdFactory::class)], $container->getDefinition(ApiUserProvider::class)->getArguments());
        self::assertEquals([new Reference('logger')], $container->getDefinition(BearerChallenge::class)->getArguments());
    }

    private function load(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', sys_get_temp_dir());
        $extension = new PlatformSecurityBundle()->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([], $container);

        return $container;
    }
}
