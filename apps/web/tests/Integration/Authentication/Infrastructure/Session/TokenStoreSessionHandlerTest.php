<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\Session;

use GardenManager\Web\Authentication\Infrastructure\Session\TokenStoreSessionHandler;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;

#[CoversClass(TokenStoreSessionHandler::class)]
final class TokenStoreSessionHandlerTest extends TestCase
{
    private const int LIFETIME = 600;
    private const string SESSION_PREFIX = 'web:session:';

    private Redis $redis;
    private TokenStore $tokens;
    private TokenStoreSessionHandler $handler;
    private string $sessionId;

    protected function setUp(): void
    {
        $this->redis = Valkey::connect();
        $this->tokens = new TokenStore($this->redis, random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES), self::LIFETIME);
        $this->handler = new TokenStoreSessionHandler(
            new RedisSessionHandler($this->redis, ['prefix' => self::SESSION_PREFIX, 'ttl' => self::LIFETIME]),
            $this->tokens,
        );
        $this->sessionId = bin2hex(random_bytes(16));
        $this->handler->open('', 'test_session');
        $this->tokens->save($this->sessionId, new OidcTokens('access', 'id', 'refresh', null, time()));
        $this->redis->expire(TokenStore::PREFIX . $this->sessionId, 5);
    }

    protected function tearDown(): void
    {
        $this->redis->del(self::SESSION_PREFIX . $this->sessionId, TokenStore::PREFIX . $this->sessionId);
    }

    public function testWritingTheSessionRestartsTheLifetimeOfItsTokens(): void
    {
        self::assertTrue($this->handler->write($this->sessionId, 'data'));

        self::assertSame('data', $this->redis->get(self::SESSION_PREFIX . $this->sessionId));
        self::assertSame('data', $this->handler->read($this->sessionId));
        self::assertGreaterThan(self::LIFETIME - 10, $this->redis->ttl(TokenStore::PREFIX . $this->sessionId));
    }

    public function testUpdatingTheTimestampOfTheSessionRestartsTheLifetimeOfItsTokens(): void
    {
        $this->handler->write($this->sessionId, 'data');
        $this->redis->expire(TokenStore::PREFIX . $this->sessionId, 5);

        self::assertTrue($this->handler->updateTimestamp($this->sessionId, 'data'));

        self::assertGreaterThan(self::LIFETIME - 10, $this->redis->ttl(TokenStore::PREFIX . $this->sessionId));
    }

    public function testDestroyingTheSessionDeletesItsTokens(): void
    {
        $this->handler->write($this->sessionId, 'data');

        self::assertTrue($this->handler->destroy($this->sessionId));

        self::assertSame(0, $this->redis->exists(self::SESSION_PREFIX . $this->sessionId, TokenStore::PREFIX . $this->sessionId));
    }

    public function testALateWriteOfAConcurrentRequestDoesNotBringADestroyedSessionBack(): void
    {
        $this->handler->write($this->sessionId, 'data');
        self::assertSame('data', $this->handler->read($this->sessionId));

        $logout = new TokenStoreSessionHandler(new RedisSessionHandler($this->redis, ['prefix' => self::SESSION_PREFIX, 'ttl' => self::LIFETIME]), $this->tokens);
        self::assertTrue($logout->destroy($this->sessionId));

        self::assertTrue($this->handler->write($this->sessionId, 'changed'));
        self::assertSame(0, $this->redis->exists(self::SESSION_PREFIX . $this->sessionId, TokenStore::PREFIX . $this->sessionId));
    }

    public function testEmptyingTheSessionDeletesItsTokens(): void
    {
        $this->handler->write($this->sessionId, 'data');

        $this->handler->write($this->sessionId, '');

        self::assertSame(0, $this->redis->exists(self::SESSION_PREFIX . $this->sessionId, TokenStore::PREFIX . $this->sessionId));
    }

    public function testCreatesAndValidatesSessionIdsLikeTheSessionHandler(): void
    {
        $this->handler->write($this->sessionId, 'data');

        self::assertTrue($this->handler->validateId($this->sessionId));
        self::assertFalse($this->handler->validateId($this->handler->create_sid()));
        self::assertTrue($this->handler->close());
    }
}
