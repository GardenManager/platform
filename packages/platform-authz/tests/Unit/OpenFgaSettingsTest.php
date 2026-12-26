<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit;

use GardenManager\Platform\Authz\OpenFgaSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenFgaSettings::class)]
final class OpenFgaSettingsTest extends TestCase
{
    private const string STORE = '01KAAAAAAAAAAAAAAAAAAAAAAA';
    private const string MODEL = '01KBBBBBBBBBBBBBBBBBBBBBBB';

    public function testTheEnvironmentOfMakeFgaApplyNamesTheStoreAndTheModel(): void
    {
        $settings = OpenFgaSettings::fromEnvironment(['OPENFGA_API_URL' => 'http://openfga:8080', 'OPENFGA_STORE_ID' => self::STORE, 'OPENFGA_MODEL_ID' => self::MODEL], 0.5);

        self::assertSame('http://openfga:8080', $settings->apiUrl);
        self::assertSame(self::STORE, $settings->storeId);
        self::assertSame(self::MODEL, $settings->modelId);
        self::assertSame(0.5, $settings->timeout);
        self::assertSame('http://openfga:8080/stores/' . self::STORE . '/check', $settings->storeUrl('check'));
        self::assertSame(OpenFgaSettings::DEFAULT_TIMEOUT, new OpenFgaSettings('https://fga.example/api/', self::STORE, self::MODEL)->timeout);
        self::assertSame('https://fga.example/api/stores/' . self::STORE . '/read', new OpenFgaSettings('https://fga.example/api/', self::STORE, self::MODEL)->storeUrl('read'));
    }

    public function testAMissingVariableIsNamed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('OPENFGA_MODEL_ID is not set');

        OpenFgaSettings::fromEnvironment(['OPENFGA_API_URL' => 'http://openfga:8080', 'OPENFGA_STORE_ID' => self::STORE, 'OPENFGA_MODEL_ID' => '']);
    }

    public function testAServerWithoutAuthenticationNeedsNoToken(): void
    {
        $environment = ['OPENFGA_API_URL' => 'http://openfga:8080', 'OPENFGA_STORE_ID' => self::STORE, 'OPENFGA_MODEL_ID' => self::MODEL];

        self::assertNull(OpenFgaSettings::fromEnvironment($environment)->apiToken);
        self::assertNull(OpenFgaSettings::fromEnvironment([...$environment, 'OPENFGA_API_TOKEN' => ''])->apiToken);
        self::assertSame('s3cret', OpenFgaSettings::fromEnvironment([...$environment, 'OPENFGA_API_TOKEN' => 's3cret'])->apiToken);
    }

    public function testATokenThatNoHeaderMayHoldIsRefusedWithoutNamingIt(): void
    {
        try {
            new OpenFgaSettings('http://openfga:8080', self::STORE, self::MODEL, apiToken: "s3cret\n");
            self::fail('The token was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('OPENFGA_API_TOKEN', $exception->getMessage());
            self::assertStringNotContainsString('s3cret', $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, string, string, float}>
     */
    public static function invalid(): iterable
    {
        yield 'a URL without a scheme' => ['openfga:8080', self::STORE, self::MODEL, 1.0];
        yield 'a URL with a query' => ['http://openfga:8080/?a=b', self::STORE, self::MODEL, 1.0];
        yield 'a store id that is no ULID' => ['http://openfga:8080', 'store', self::MODEL, 1.0];
        yield 'a model id in lowercase' => ['http://openfga:8080', self::STORE, strtolower(self::MODEL), 1.0];
        yield 'no timeout' => ['http://openfga:8080', self::STORE, self::MODEL, 0.0];
    }

    #[DataProvider('invalid')]
    public function testInvalidSettingsAreRefused(string $url, string $store, string $model, float $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);

        new OpenFgaSettings($url, $store, $model, $timeout);
    }
}
