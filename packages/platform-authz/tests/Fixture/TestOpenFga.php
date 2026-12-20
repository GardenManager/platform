<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture;

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Testing\TestStores;
use LogicException;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The OpenFGA of the integration tests, at PLATFORM_TEST_OPENFGA_URL, and the models of tests/Fixture.
 */
final class TestOpenFga
{
    public static function apiUrl(): string
    {
        $url = getenv('PLATFORM_TEST_OPENFGA_URL');

        return is_string($url) && '' !== $url ? $url : throw new LogicException('PLATFORM_TEST_OPENFGA_URL is not set; the qa container sets it.');
    }

    public static function stores(): TestStores
    {
        return new TestStores(HttpClient::create(), self::apiUrl());
    }

    /**
     * @param 'model'|'model-admins-only' $name
     */
    public static function model(string $name = 'model'): string
    {
        $json = file_get_contents(sprintf('%s/%s.json', __DIR__, $name));

        return false !== $json ? $json : throw new LogicException(sprintf('The model %s cannot be read.', $name));
    }

    public static function client(OpenFgaSettings $settings): OpenFgaClient
    {
        return new OpenFgaClient(HttpClient::create(), $settings);
    }
}
