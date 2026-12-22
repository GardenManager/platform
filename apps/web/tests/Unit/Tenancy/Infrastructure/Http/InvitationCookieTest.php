<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Tenancy\Infrastructure\Http;

use GardenManager\Web\Tenancy\Infrastructure\Http\InvitationCookie;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(InvitationCookie::class)]
final class InvitationCookieTest extends TestCase
{
    private const string TOKEN = 'q0Yw3v8Zk1nB5tR7uX9pL2mC4dF6gH8jK0sA1eI3oU5';

    private string $key;
    private InvitationCookie $cookie;

    protected function setUp(): void
    {
        $this->key = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
        $this->cookie = new InvitationCookie($this->key);
    }

    public function testKeepsTheTokenEncryptedForAnHourOnTheInvitationPageOnly(): void
    {
        $kept = $this->kept($this->cookie);

        self::assertSame(['/invitation', true, true, 'lax', null], [$kept->getPath(), $kept->isSecure(), $kept->isHttpOnly(), $kept->getSameSite(), $kept->getDomain()]);
        self::assertEqualsWithDelta(time() + 3600, $kept->getExpiresTime(), 5);
        self::assertStringNotContainsString(self::TOKEN, (string) base64_decode(strtr((string) $kept->getValue(), '-_', '+/'), true));
        self::assertNotSame($kept->getValue(), $this->kept($this->cookie)->getValue());
        self::assertSame(self::TOKEN, $this->cookie->token($this->request((string) $kept->getValue())));
    }

    public function testAValueThatIsOutOfTimeChangedOrOfAnotherKeyHoldsNoToken(): void
    {
        $value = (string) $this->kept($this->cookie)->getValue();
        $changed = substr($value, 0, -2) . ('A' === $value[-2] ? 'B' : 'A') . $value[-1];

        self::assertNull($this->cookie->token($this->request((string) $this->kept(new InvitationCookie($this->key, 0))->getValue())), 'The browser may keep a cookie past its expiry.');
        foreach ([$changed, substr($value, 0, 40), '', 'nonsense!', self::TOKEN, 'A'] as $other) {
            self::assertNull($this->cookie->token($this->request($other)), $other);
        }
        self::assertNull(new InvitationCookie(random_bytes(32))->token($this->request($value)));
        self::assertNull($this->cookie->token(new Request()));
        self::assertNull($this->cookie->token(new Request(cookies: [InvitationCookie::NAME => [$value]])));
    }

    public function testTheMarkTellsInvitationsApartWithoutTheTokenOrItsHash(): void
    {
        $mark = $this->cookie->mark(self::TOKEN);

        self::assertSame($mark, $this->cookie->mark(self::TOKEN));
        self::assertNotSame($mark, $this->cookie->mark(strrev(self::TOKEN)));
        self::assertNotContains($mark, [self::TOKEN, hash('sha256', self::TOKEN), new InvitationCookie(random_bytes(32))->mark(self::TOKEN)]);
    }

    public function testForgettingClearsTheSameCookie(): void
    {
        $response = new Response();
        $this->cookie->forget($response);

        $cookie = $response->headers->getCookies()[0] ?? self::fail('No cookie was cleared.');
        self::assertSame([InvitationCookie::NAME, '/invitation', true], [$cookie->getName(), $cookie->getPath(), $cookie->isCleared()]);
    }

    public function testRefusesAKeyThatIsNot32Bytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new InvitationCookie(substr($this->key, 1));
    }

    private function kept(InvitationCookie $cookie): Cookie
    {
        $response = new Response();
        $cookie->keep($response, self::TOKEN);

        return $response->headers->getCookies()[0] ?? self::fail('No cookie was set.');
    }

    private function request(string $value): Request
    {
        return new Request(cookies: [InvitationCookie::NAME => $value]);
    }
}
