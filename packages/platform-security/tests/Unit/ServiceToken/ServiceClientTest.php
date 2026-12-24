<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\ServiceToken;

use GardenManager\Platform\Security\ServiceToken\ServiceClient;
use GardenManager\Platform\Security\ServiceToken\ServiceToken;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ServiceClient::class)]
#[CoversClass(ServiceToken::class)]
final class ServiceClientTest extends TestCase
{
    public function testReadsTheClientAndTakesAnEmptyAudienceForNone(): void
    {
        $client = ServiceClient::fromEnvironment('service-audit', 'the-secret', '');

        self::assertSame(['service-audit', 'the-secret', null], [$client->id, $client->secret, $client->audience]);
        self::assertSame('web', ServiceClient::fromEnvironment('service-audit', 'the-secret', 'web')->audience);
    }

    public function testNamesTheMissingSetting(): void
    {
        foreach (['OIDC_SERVICE_CLIENT_ID' => ['', 'the-secret'], 'OIDC_SERVICE_CLIENT_SECRET' => ['service-audit', '']] as $setting => [$id, $secret]) {
            try {
                ServiceClient::fromEnvironment($id, $secret, '');
                self::fail($setting . ' was taken.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($setting . ' is empty.', $exception->getMessage());
            }
        }
    }

    public function testADumpShowsNeitherTheSecretNorTheToken(): void
    {
        $dump = print_r([ServiceClient::fromEnvironment('service-audit', 'the-secret', ''), ServiceToken::issued('the-token', 0, 300)], true);

        self::assertStringContainsString('service-audit', $dump);
        self::assertStringNotContainsString('the-secret', $dump);
        self::assertStringNotContainsString('the-token', $dump);
    }

    public function testATokenIsReplacedThirtySecondsOrHalfItsLifetimeBeforeItExpires(): void
    {
        $token = ServiceToken::issued('the-token', 1000, 300);
        self::assertSame([1270, 1300], [$token->refreshAt, $token->expiresAt]);
        self::assertSame([true, false], [$token->isFresh(1269), $token->isFresh(1270)]);
        self::assertSame([true, false], [$token->isUsable(1294), $token->isUsable(1295)]);

        self::assertSame(1010, ServiceToken::issued('the-token', 1000, 20)->refreshAt);
        self::assertSame(1000, ServiceToken::issued('the-token', 1000, 1)->refreshAt);
    }
}
