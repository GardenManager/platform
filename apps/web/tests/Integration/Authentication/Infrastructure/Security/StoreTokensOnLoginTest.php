<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Infrastructure\Security\StoreTokensOnLogin;
use GardenManager\Web\Authentication\Infrastructure\Security\WebUser;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use UnexpectedValueException;

#[CoversClass(StoreTokensOnLogin::class)]
final class StoreTokensOnLoginTest extends TestCase
{
    private const int NOW = 1_799_999_700;

    private Redis $redis;
    private TokenStore $store;
    private Session $session;
    private PostAuthenticationToken $token;
    private TokenStorage $tokenStorage;

    protected function setUp(): void
    {
        $this->redis = Valkey::connect();
        $this->store = new TokenStore($this->redis, random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), 600);
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->start();
        $this->token = new PostAuthenticationToken(new WebUser('cec7633c-828d-5577-8a4a-bbc0cc5aacfe', 'Alice Example'), 'main', ['ROLE_USER']);
        $this->tokenStorage = new TokenStorage();
        $this->tokenStorage->setToken($this->token);
    }

    protected function tearDown(): void
    {
        $this->redis->del(TokenStore::PREFIX . $this->session->getId());
    }

    public function testMovesTheTokensFromTheSecurityTokenToTheStoreUnderTheSessionId(): void
    {
        $this->token->setAttributes([
            'oauth2_access_token' => 'access',
            'oidc_id_token' => 'id',
            'oauth2_refresh_token' => 'refresh',
            'oauth2_access_token_expires_at' => 1_800_000_000,
            'oidc_sid' => 'provider-session',
        ]);

        $this->login();

        self::assertEquals(new OidcTokens('access', 'id', 'refresh', 1_800_000_000, self::NOW), $this->store->load($this->session->getId()));
        self::assertSame(['oidc_sid' => 'provider-session'], $this->token->getAttributes());
        self::assertSame($this->token, $this->tokenStorage->getToken());
    }

    public function testAnEmptyRefreshTokenAndNoExpiryAreStoredAsNone(): void
    {
        $this->token->setAttributes(['oauth2_access_token' => 'access', 'oidc_id_token' => 'id', 'oauth2_refresh_token' => '', 'oauth2_access_token_expires_at' => null]);

        $this->login();

        self::assertEquals(new OidcTokens('access', 'id', null, null, self::NOW), $this->store->load($this->session->getId()));
        self::assertSame([], $this->token->getAttributes());
    }

    public function testALoginWhoseTokensCannotBeStoredIsUndoneWithoutLeavingThemOnTheToken(): void
    {
        $this->store = new TokenStore(new Redis(), random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), 600);
        $this->token->setAttributes(['oauth2_access_token' => 'access', 'oidc_id_token' => 'id', 'oauth2_refresh_token' => 'refresh', 'oidc_sid' => 'provider-session']);

        try {
            $this->login();
            self::fail('The login went on without its tokens.');
        } catch (RedisException) {
        }

        self::assertNull($this->tokenStorage->getToken());
        self::assertSame(['oidc_sid' => 'provider-session'], $this->token->getAttributes());
    }

    public function testALoginWithAnAccessTokenButNoIdTokenIsUndone(): void
    {
        $this->token->setAttributes(['oauth2_access_token' => 'access', 'oidc_id_token' => null]);

        try {
            $this->login();
            self::fail('The login went on without an ID token.');
        } catch (UnexpectedValueException) {
        }

        self::assertNull($this->tokenStorage->getToken());
        self::assertSame([], $this->token->getAttributes());
        self::assertNull($this->store->load($this->session->getId()));
    }

    public function testLeavesALoginWithoutOidcTokensAlone(): void
    {
        $this->token->setAttributes(['other' => 'value']);

        $this->login();

        self::assertNull($this->store->load($this->session->getId()));
        self::assertSame(['other' => 'value'], $this->token->getAttributes());
        self::assertSame($this->token, $this->tokenStorage->getToken());
    }

    private function login(): void
    {
        $request = new Request();
        $request->setSession($this->session);

        new StoreTokensOnLogin($this->store, $this->tokenStorage, new MockClock('@' . self::NOW))(new LoginSuccessEvent(
            self::createStub(AuthenticatorInterface::class),
            new SelfValidatingPassport(new UserBadge('subject')),
            $this->token,
            $request,
            null,
            'main',
        ));
    }
}
