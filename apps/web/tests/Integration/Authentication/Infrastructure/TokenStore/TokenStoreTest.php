<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\Valkey;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;

#[CoversClass(TokenStore::class)]
#[CoversClass(OidcTokens::class)]
final class TokenStoreTest extends TestCase
{
    private const int LIFETIME = 600;

    private Redis $redis;
    private string $key;
    private TokenStore $store;
    private string $sessionId;
    private string $otherSessionId;
    private OidcTokens $tokens;

    protected function setUp(): void
    {
        $this->redis = Valkey::connect();
        $this->key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $this->store = new TokenStore($this->redis, $this->key, self::LIFETIME);
        $this->sessionId = bin2hex(random_bytes(16));
        $this->otherSessionId = bin2hex(random_bytes(16));
        $this->tokens = new OidcTokens('access-' . bin2hex(random_bytes(8)), 'id-' . bin2hex(random_bytes(8)), 'refresh-' . bin2hex(random_bytes(8)), time() + 300, time());
    }

    protected function tearDown(): void
    {
        $this->redis->del(TokenStore::PREFIX . $this->sessionId, TokenStore::PREFIX . $this->otherSessionId);
    }

    public function testKeepsTheTokensOfASessionEncryptedUnderItsIdForTheLifetimeOfASession(): void
    {
        $this->store->save($this->sessionId, $this->tokens);

        self::assertEquals($this->tokens, $this->store->load($this->sessionId));
        $stored = $this->redis->get(TokenStore::PREFIX . $this->sessionId);
        self::assertIsString($stored);
        foreach ([$this->tokens->accessToken, $this->tokens->idToken, (string) $this->tokens->refreshToken, 'access_token'] as $plaintext) {
            self::assertStringNotContainsString($plaintext, $stored);
        }
        self::assertGreaterThan(self::LIFETIME - 10, $this->redis->ttl(TokenStore::PREFIX . $this->sessionId));
    }

    public function testASessionWithoutTokensHasNone(): void
    {
        self::assertNull($this->store->load($this->sessionId));
    }

    public function testTheTokensOfOneSessionDoNotDecryptUnderAnother(): void
    {
        $this->store->save($this->sessionId, $this->tokens);
        $stored = $this->redis->get(TokenStore::PREFIX . $this->sessionId);
        self::assertIsString($stored);
        $this->redis->set(TokenStore::PREFIX . $this->otherSessionId, $stored);

        self::assertNull($this->store->load($this->otherSessionId));
    }

    public function testTheTokensDoNotDecryptWithAnotherKey(): void
    {
        $this->store->save($this->sessionId, $this->tokens);

        $other = new TokenStore($this->redis, random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), self::LIFETIME);
        self::assertNull($other->load($this->sessionId));
    }

    public function testTouchingRestartsTheLifetime(): void
    {
        $this->store->save($this->sessionId, $this->tokens);
        $this->redis->expire(TokenStore::PREFIX . $this->sessionId, 5);

        $this->store->touch($this->sessionId);

        self::assertGreaterThan(self::LIFETIME - 10, $this->redis->ttl(TokenStore::PREFIX . $this->sessionId));
    }

    public function testDeletingRemovesTheTokens(): void
    {
        $this->store->save($this->sessionId, $this->tokens);

        $this->store->delete($this->sessionId);

        self::assertSame(0, $this->redis->exists(TokenStore::PREFIX . $this->sessionId));
        self::assertNull($this->store->load($this->sessionId));
    }

    public function testTakingTheTokensGivesThemOnce(): void
    {
        $this->store->save($this->sessionId, $this->tokens);

        self::assertEquals($this->tokens, $this->store->take($this->sessionId));
        self::assertNull($this->store->take($this->sessionId));
        self::assertNull($this->store->load($this->sessionId));
    }

    public function testReplacesTheTokensAndRestartsTheirLifetimeWhileTheSessionHasAny(): void
    {
        $this->store->save($this->sessionId, $this->tokens);
        $this->redis->expire(TokenStore::PREFIX . $this->sessionId, 5);
        $refreshed = new OidcTokens('refreshed', 'id', 'rotated', time() + 300, time());

        self::assertTrue($this->store->replace($this->sessionId, $refreshed));

        self::assertEquals($refreshed, $this->store->load($this->sessionId));
        self::assertGreaterThan(self::LIFETIME - 10, $this->redis->ttl(TokenStore::PREFIX . $this->sessionId));
    }

    public function testDoesNotBringBackTheTokensOfASessionThatEnded(): void
    {
        $this->store->save($this->sessionId, $this->tokens);
        $this->store->delete($this->sessionId);

        self::assertFalse($this->store->replace($this->sessionId, $this->tokens));

        self::assertSame(0, $this->redis->exists(TokenStore::PREFIX . $this->sessionId));
    }

    public function testADecryptedValueThatIsNoSetOfTokensIsNone(): void
    {
        $name = TokenStore::PREFIX . $this->sessionId;
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $this->redis->set($name, $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('{"access_token":"access"}', $name, $nonce, $this->key));

        self::assertNull($this->store->load($this->sessionId));
    }

    public function testRefusesAKeyThatIsNot32Bytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TokenStore($this->redis, substr($this->key, 1), self::LIFETIME);
    }

    public function testRefusesALifetimeBelowOneSecond(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TokenStore($this->redis, $this->key, 0);
    }

    public function testRefusesAnEmptySessionId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->store->save('', $this->tokens);
    }
}
