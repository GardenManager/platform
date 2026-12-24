<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\RetryWithRefreshedToken;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\RevokedAccessToken;
use GardenManager\Web\Tests\Fixture\Services;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubAuditApi;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A page that still uses an access token which another request replaced, at a provider that revokes it at once.
 */
#[CoversClass(RetryWithRefreshedToken::class)]
final class RevokedAccessTokenTest extends WebTestCase
{
    use Services;
    use SignsIn;

    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';

    #[TestWith([StubIdentityApi::BASE_URI])]
    #[TestWith([StubAuditApi::BASE_URI])]
    public function testThePageGoesOnWithTheNewTokenInTheSameSession(string $baseUri): void
    {
        $browser = self::createClient();
        StubOidcProvider::start('3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77', 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        StubAuditApi::start();
        self::signIn($browser);
        $browser->disableReboot();
        $sessionId = $browser->getRequest()->getSession()->getId();
        $store = self::service(TokenStore::class);
        $old = $store->load($sessionId);
        self::assertNotNull($old);
        $refusals = 0;
        RevokedAccessToken::at($baseUri, $old->accessToken, static function () use ($store, $sessionId, $old, &$refusals): void {
            ++$refusals;
            $store->save($sessionId, new OidcTokens('new-access-token', $old->idToken, 'new-refresh-token', time() + 300, $old->loggedInAt));
        });

        $browser->request('GET', self::APP . '/t/' . StubIdentityApi::TENANT_ID . '/audit-log');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $refusals);
        self::assertSame($sessionId, $browser->getRequest()->getSession()->getId());
        self::assertSame(['Bearer new-access-token'], StubAuditApi::requests()[count(StubAuditApi::requests()) - 1]['headers']['authorization'] ?? null);
    }
}
