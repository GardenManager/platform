<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use GardenManager\Platform\Observability\Log\Redaction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Redaction::class)]
final class RedactionTest extends TestCase
{
    private const string JWT = 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJhbGljZSJ9.c2lnbmF0dXJlLW9mLXRoZS10b2tlbg';

    /**
     * @return iterable<string, array{string}>
     */
    public static function sensitiveKeys(): iterable
    {
        foreach (['authorization', 'Authorization', 'proxy-authorization', 'cookie', 'Set-Cookie', 'cookies', 'token', 'access_token', 'accessToken', 'id_token', 'refresh_token', 'oauth2_access_token', 'csrf_token', 'tokens', 'password', 'PHP_AUTH_PW', 'passwd', 'secret', 'client_secret', 'clientSecret', 'api_key', 'X-Api-Key', 'credentials'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('sensitiveKeys')]
    public function testTheValueOfASensitiveKeyIsRedacted(string $key): void
    {
        self::assertSame([$key => Redaction::REDACTED], new Redaction()->value([$key => 'value']));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ordinaryKeys(): iterable
    {
        foreach (['message', 'token_type', 'route', 'request_uri', 'authenticator', 'principal_id', 'tokenizer', 'expires_in'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('ordinaryKeys')]
    public function testTheValueOfAnOrdinaryKeyIsKept(string $key): void
    {
        self::assertSame([$key => 'value'], new Redaction()->value([$key => 'value']));
    }

    public function testSensitiveKeysAreRedactedAtAnyDepthWhateverTheirValue(): void
    {
        $value = ['request' => ['headers' => ['authorization' => ['Bearer abcdefghijkl'], 'accept' => 'text/html'], 'cookies' => ['a' => 'b']]];

        self::assertSame(
            ['request' => ['headers' => ['authorization' => Redaction::REDACTED, 'accept' => 'text/html'], 'cookies' => Redaction::REDACTED]],
            new Redaction()->value($value),
        );
    }

    public function testANullUnderASensitiveKeyStaysNull(): void
    {
        self::assertSame(['token' => null], new Redaction()->value(['token' => null]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        yield 'a JWT' => ['the token ' . self::JWT . ' expired', 'the token [redacted] expired'];
        yield 'a JWT without a signature' => ['eyJhbGciOiJub25lIn0.eyJzdWIiOiJhbGljZSJ9.', '[redacted]'];
        yield 'an authorization header' => ['Authorization: Bearer abc.DEF-ghi_jkl~mno+pq/rs==', 'Authorization: [redacted]'];
        yield 'header lines' => ["GET / HTTP/1.1\r\nAccept:          text/html\r\nCookie:          __Host-gm_session=abc123; other=1\r\nProxy-Authorization: Basic YWxpY2U6c2VjcmV0\r\nX-Api-Key: k3y\r\n", "GET / HTTP/1.1\r\nAccept:          text/html\r\nCookie:          [redacted]\r\nProxy-Authorization: [redacted]\r\nX-Api-Key: [redacted]\r\n"];
        yield 'a set-cookie header' => ['set-cookie: __Host-gm_session=abc123; path=/; secure; httponly', 'set-cookie: [redacted]'];
        yield 'a bearer credential in a sentence' => ['refused Bearer abc.DEF-ghi_jkl~mno+pq/rs==', 'refused Bearer [redacted]'];
        yield 'a bearer credential without a digit' => ['Bearer AbcDefGhiJklMnoPqrStuVwx', 'Bearer [redacted]'];
        yield 'a basic credential' => ['basic YWxpY2U6c2VjcmV0', 'basic [redacted]'];
        yield 'a short basic credential' => ['Upstream refused Basic Ym9iOmh1bnRlcjI=.', 'Upstream refused Basic [redacted].'];
        yield 'a class named like a header' => ['TypeError: "Symfony\Component\HttpFoundation\Cookie::create(): Argument #1 ($name) must be of type string"', 'TypeError: "Symfony\Component\HttpFoundation\Cookie::create(): Argument #1 ($name) must be of type string"'];
        yield 'a short word after bearer' => ['Bearer error="invalid_token"', 'Bearer error="invalid_token"'];
        yield 'words after basic and bearer' => ['Basic authentication is required, Bearer authentication failed', 'Basic authentication is required, Bearer authentication failed'];
        yield 'the code and state of a callback' => ['https://app.gm.localtest.me/oidc/callback?code=abc123&state=xyz&iss=https%3A%2F%2Fauth', 'https://app.gm.localtest.me/oidc/callback?code=[redacted]&state=[redacted]&iss=https%3A%2F%2Fauth'];
        yield 'a token parameter in a fragment' => ['https://app/#access_token=abc&token_type=Bearer', 'https://app/#access_token=[redacted]&token_type=Bearer'];
        yield 'a secret parameter' => ['/token?client_secret=s3cr3t&grant_type=x', '/token?client_secret=[redacted]&grant_type=x'];
        yield 'a search for a person' => ['Request: "GET https://api.gm.localtest.me/identity/v1/tenants/1/members?cursor=a1&search=sam@example.com"', 'Request: "GET https://api.gm.localtest.me/identity/v1/tenants/1/members?cursor=a1&search=[redacted]"'];
        yield 'a search in the target of a login' => ['https://app/login?target=%2Ft%2F1%2Fmembers%3Fcursor%3Da1%26search%3Dsam%2540example.com&x=1', 'https://app/login?target=%2Ft%2F1%2Fmembers%3Fcursor%3Da1%26search%3D[redacted]&x=1'];
        yield 'a token encoded twice' => ['/a?b=%252Fc%253Ftoken%253Dabc%2526d%253De', '/a?b=%252Fc%253Ftoken%253D[redacted]'];
        yield 'ordinary text' => ['Matched route "home_landing".', 'Matched route "home_landing".'];
        yield 'a class name with bearer' => ['GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient::request', 'GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient::request'];
    }

    #[DataProvider('texts')]
    public function testCredentialsInTextAreRedacted(string $text, string $redacted): void
    {
        self::assertSame($redacted, new Redaction()->text($text));
        self::assertSame(['message' => $redacted], new Redaction()->value(['message' => $text]));
    }

    public function testOtherScalarsAreKept(): void
    {
        self::assertSame(['count' => 3, 'ratio' => 0.5, 'ok' => true, 'none' => null], new Redaction()->value(['count' => 3, 'ratio' => 0.5, 'ok' => true, 'none' => null]));
    }
}
