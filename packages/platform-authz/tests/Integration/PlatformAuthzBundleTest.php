<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\Checker\OpenFgaPermissionChecker;
use GardenManager\Platform\Authz\Checker\ValkeyPrincipalActivity;
use GardenManager\Platform\Authz\Exception\PermissionCheckUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\PlatformAuthzBundle;
use GardenManager\Platform\Authz\Testing\RecordingHttpClient;
use GardenManager\Platform\Authz\Tests\Fixture\TestKernel;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\Tests\Fixture\TestValkey;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

#[CoversClass(PlatformAuthzBundle::class)]
final class PlatformAuthzBundleTest extends TestCase
{
    private const array SETTINGS = ['OPENFGA_API_URL', 'OPENFGA_STORE_ID', 'OPENFGA_MODEL_ID', 'OPENFGA_API_TOKEN'];

    private ?TestKernel $kernel = null;
    private ?OpenFgaSettings $store = null;
    private Principal $alice;

    protected function setUp(): void
    {
        $this->alice = Principal::user(Uuid::v4());
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        foreach (self::SETTINGS as $name) {
            unset($_SERVER[$name]);
        }
        if (null !== $this->store) {
            TestOpenFga::stores()->delete($this->store);
        }
        TestValkey::connection()->del(ValkeyPrincipalActivity::key($this->alice));
    }

    public function testAWorkerKeepsItsClientAndForgetsTheAnswersOfARequestAtItsReset(): void
    {
        $this->store = TestOpenFga::stores()->create('platform-authz-bundle', TestOpenFga::model());
        $_SERVER['OPENFGA_API_URL'] = $this->store->apiUrl;
        $_SERVER['OPENFGA_STORE_ID'] = $this->store->storeId;
        $_SERVER['OPENFGA_MODEL_ID'] = $this->store->modelId;
        $_SERVER['OPENFGA_API_TOKEN'] = 'preshared-key';
        $container = $this->boot();
        $tenant = new ObjectReference('tenant', new Ulid());
        $client = $container->get(OpenFgaClient::class);
        self::assertInstanceOf(OpenFgaClient::class, $client);
        self::assertSame('preshared-key', $client->settings->apiToken);
        $client->write([new TupleKey((string) $this->alice, 'member', (string) $tenant)]);
        $checker = $container->get(OpenFgaPermissionChecker::class);
        self::assertInstanceOf(OpenFgaPermissionChecker::class, $checker);

        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $tenant, false));
        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $tenant, false));
        $resetter = $container->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        self::assertTrue($checker->isGranted($this->alice, 'can_view_tenant', $tenant, false));

        self::assertSame($client, $container->get(OpenFgaClient::class));
        $http = $container->get(RecordingHttpClient::class);
        self::assertInstanceOf(RecordingHttpClient::class, $http);
        self::assertSame(['write', 'check', 'check'], array_map(static fn(array $request): string => basename($request['url']), $http->requests));
    }

    public function testAContainerWithoutTheSettingsBootsAndDeniesAtTheFirstCheck(): void
    {
        $checker = $this->boot()->get(OpenFgaPermissionChecker::class);
        self::assertInstanceOf(OpenFgaPermissionChecker::class, $checker);

        $this->expectException(PermissionCheckUnavailable::class);
        $this->expectExceptionMessageIsOrContains('OPENFGA_API_URL');
        $checker->isGranted($this->alice, 'can_view_tenant', new ObjectReference('tenant', new Ulid()), false);
    }

    private function boot(): ContainerInterface
    {
        $this->kernel = new TestKernel();
        $this->kernel->boot();

        return $this->kernel->getContainer();
    }
}
