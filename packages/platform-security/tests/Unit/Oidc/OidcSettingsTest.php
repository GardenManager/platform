<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit\Oidc;

use GardenManager\Platform\Security\Oidc\AccessTokenHandlerType;
use GardenManager\Platform\Security\Oidc\OidcSettings;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OidcSettings::class)]
#[CoversClass(AccessTokenHandlerType::class)]
final class OidcSettingsTest extends TestCase
{
    private const string DISCOVERY_URL = 'https://auth.gm.localtest.me/application/o/web/.well-known/openid-configuration';
    private const string ISSUER = 'https://auth.gm.localtest.me/';

    public function testReadsTheSettingsOfDevelopment(): void
    {
        $settings = OidcSettings::fromEnvironment(self::DISCOVERY_URL, self::ISSUER, 'web', 'sub', 'oidc');

        self::assertSame(self::DISCOVERY_URL, $settings->discoveryUrl);
        self::assertSame('https://auth.gm.localtest.me/application/o/web/', $settings->discoveryBaseUri());
        self::assertSame(self::ISSUER, $settings->issuer);
        self::assertSame(['web'], $settings->audiences);
        self::assertSame('sub', $settings->subjectClaim);
        self::assertSame(AccessTokenHandlerType::Oidc, $settings->accessTokenHandler);
    }

    public function testTheBaseOfADocumentUnderTheIssuerIsTheIssuerWithASlash(): void
    {
        $settings = OidcSettings::fromEnvironment('https://mock.gm.localtest.me/default/.well-known/openid-configuration', 'https://mock.gm.localtest.me/default', 'web', 'sub', 'oidc');

        self::assertSame('https://mock.gm.localtest.me/default/', $settings->discoveryBaseUri());
    }

    public function testALoopbackHostMayUsePlainHttp(): void
    {
        $settings = OidcSettings::fromEnvironment('http://localhost:8080/default/.well-known/openid-configuration', 'http://localhost:8080/default', 'web', 'sub', 'oidc');

        self::assertSame('http://localhost:8080/default/', $settings->discoveryBaseUri());
    }

    public function testAudiencesAreACommaSeparatedListWithoutBlanks(): void
    {
        $settings = OidcSettings::fromEnvironment(self::DISCOVERY_URL, self::ISSUER, ' web, api ,,default ', 'sub', 'oidc_user_info');

        self::assertSame(['web', 'api', 'default'], $settings->audiences);
        self::assertSame(AccessTokenHandlerType::OidcUserInfo, $settings->accessTokenHandler);
    }

    public function testServiceClientsMapAClientIdToAServiceName(): void
    {
        $settings = OidcSettings::fromEnvironment(self::DISCOVERY_URL, self::ISSUER, 'web', 'sub', 'oidc', ' service-audit=audit ,, 0123=identity,a=b=notification ');

        self::assertSame(['service-audit' => 'audit', '0123' => 'identity', 'a=b' => 'notification'], $settings->serviceClients);
        self::assertSame([], OidcSettings::fromEnvironment(self::DISCOVERY_URL, self::ISSUER, 'web', 'sub', 'oidc')->serviceClients);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidServiceClients(): iterable
    {
        yield 'no name' => ['service-audit', '"service-audit", which is not'];
        yield 'an empty name' => ['service-audit=', 'which is not'];
        yield 'an empty client id' => ['=audit', 'which is not'];
        yield 'a name of no service' => ['service-audit=Audit', 'which is not'];
        yield 'a client twice' => ['service-audit=audit,service-audit=identity', 'names the client "service-audit" twice'];
        yield 'the client of the users' => ['web=identity', 'in OIDC_AUDIENCES and in OIDC_SERVICE_CLIENTS'];
    }

    #[DataProvider('invalidServiceClients')]
    public function testRefusesInvalidServiceClients(string $serviceClients, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);

        OidcSettings::fromEnvironment(self::DISCOVERY_URL, self::ISSUER, 'web', 'sub', 'oidc', $serviceClients);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string, string}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'no discovery URL' => ['', self::ISSUER, 'web', 'sub', 'oidc', 'OIDC_DISCOVERY_URL'];
        yield 'a base instead of a document' => ['https://auth.gm.localtest.me/application/o/web/', self::ISSUER, 'web', 'sub', 'oidc', 'OIDC_DISCOVERY_URL'];
        yield 'a document without a host' => ['/application/o/web/.well-known/openid-configuration', self::ISSUER, 'web', 'sub', 'oidc', 'OIDC_DISCOVERY_URL'];
        yield 'a document with a query' => [self::DISCOVERY_URL . '?x=1', self::ISSUER, 'web', 'sub', 'oidc', 'OIDC_DISCOVERY_URL'];
        yield 'a document over plain HTTP' => ['http://auth.gm.localtest.me/application/o/web/.well-known/openid-configuration', self::ISSUER, 'web', 'sub', 'oidc', 'OIDC_DISCOVERY_URL'];
        yield 'no issuer' => [self::DISCOVERY_URL, '', 'web', 'sub', 'oidc', 'OIDC_ISSUER'];
        yield 'no audience' => [self::DISCOVERY_URL, self::ISSUER, ' , ', 'sub', 'oidc', 'OIDC_AUDIENCES'];
        yield 'no subject claim' => [self::DISCOVERY_URL, self::ISSUER, 'web', '', 'oidc', 'OIDC_SUBJECT_CLAIM'];
        yield 'an unknown handler' => [self::DISCOVERY_URL, self::ISSUER, 'web', 'sub', 'oauth2', 'OIDC_ACCESS_TOKEN_HANDLER'];
    }

    #[DataProvider('invalidSettings')]
    public function testRefusesAnInvalidSettingNamingIt(string $discoveryUrl, string $issuer, string $audiences, string $subjectClaim, string $handler, string $setting): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($setting);

        OidcSettings::fromEnvironment($discoveryUrl, $issuer, $audiences, $subjectClaim, $handler);
    }
}
