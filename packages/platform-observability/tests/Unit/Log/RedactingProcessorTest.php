<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Unit\Log;

use DateTimeImmutable;
use GardenManager\Platform\Observability\Log\RedactingProcessor;
use GardenManager\Platform\Observability\Log\Redaction;
use GardenManager\Platform\Observability\Tests\Fixture\Log\LoginResult;
use GardenManager\Platform\Observability\Tests\Fixture\Log\SerializedGrant;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

#[CoversClass(RedactingProcessor::class)]
#[CoversClass(Redaction::class)]
final class RedactingProcessorTest extends TestCase
{
    private const string JWT = 'eyJhbGciOiJSUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJhbGljZSJ9.c2lnbmF0dXJlLW9mLXRoZS10b2tlbg';

    public function testTheSecurityTokenOfASuccessfulLoginLeavesItsAttributesBehind(): void
    {
        $token = new UsernamePasswordToken(new InMemoryUser('fe217bf0-b015-58f6-9a73-8385a26fd1e8', null), 'main');
        $token->setAttribute('oauth2_access_token', self::JWT);
        $token->setAttribute('oauth2_refresh_token', 'opaque-refresh-token');

        $record = $this->process('Authenticator successful!', ['token' => $token, 'authenticator' => 'OidcAuthenticator']);

        self::assertSame(['token' => Redaction::REDACTED, 'authenticator' => 'OidcAuthenticator'], $record->context);

        $encoded = (string) json_encode($this->process('Authenticated.', ['authenticated' => $token, 'tokens' => [$token]])->context);
        self::assertStringNotContainsString(self::JWT, $encoded);
        self::assertStringNotContainsString('opaque-refresh-token', $encoded);
    }

    public function testAnObjectIsNormalizedBeforeItsCredentialsAreRedacted(): void
    {
        $record = $this->process('stored', ['stored' => new LoginResult(self::JWT, 'opaque-refresh-token', 300)]);

        $encoded = (string) json_encode($record->context);
        self::assertStringNotContainsString(self::JWT, $encoded);
        self::assertStringNotContainsString('opaque-refresh-token', $encoded);
        self::assertSame(['stored' => [LoginResult::class => ['accessToken' => Redaction::REDACTED, 'refreshToken' => Redaction::REDACTED, 'expiresIn' => 300]]], $record->context);
    }

    public function testAnObjectInTheJsonFormOfAnotherIsNormalizedAndRedactedToo(): void
    {
        $record = $this->process('stored', ['session' => new SerializedGrant(self::JWT)]);

        $encoded = (string) json_encode($record->context);
        self::assertStringNotContainsString(self::JWT, $encoded);
        $session = $record->context['session'] ?? null;
        self::assertIsArray($session);
        $form = $session[SerializedGrant::class] ?? null;
        self::assertIsArray($form);
        self::assertSame(['stdClass' => ['access_token' => Redaction::REDACTED, 'raw' => Redaction::REDACTED]], $form['grant'] ?? null);
        self::assertStringContainsString('levels deep', $encoded, 'an object that holds itself ends in a marker');
    }

    public function testTheCookiesAndTheAuthorizationOfARequestAndAResponseAreRedacted(): void
    {
        $request = Request::create('https://app.gm.localtest.me/', cookies: ['__Host-gm_session' => 'the-session-id-123'], server: ['HTTP_AUTHORIZATION' => 'Bearer ' . self::JWT, 'HTTP_COOKIE' => '__Host-gm_session=the-session-id-123']);
        $response = new Response();
        $response->headers->setCookie(Cookie::create('__Host-gm_session', 'the-session-id-123'));

        $record = $this->process('Unexpected request.', ['request' => $request, 'headers' => (string) $request->headers, 'response' => $response]);

        $encoded = (string) json_encode($record->context);
        self::assertStringNotContainsString('the-session-id-123', $encoded);
        self::assertStringNotContainsString(self::JWT, $encoded);
        self::assertMatchesRegularExpression('/[^-]Cookie:\s+\[redacted\]/', $encoded);
        self::assertMatchesRegularExpression('/Set-Cookie:\s+\[redacted\]/', $encoded);
    }

    public function testTheMessageOfAnExceptionAndOfItsPreviousOneIsRedacted(): void
    {
        $exception = new RuntimeException('call failed', previous: new RuntimeException('refused Bearer ' . self::JWT));

        $record = $this->process('An exception occurred.', ['exception' => $exception]);

        $encoded = (string) json_encode($record->context);
        self::assertStringNotContainsString(self::JWT, $encoded);
        self::assertStringContainsString('refused Bearer [redacted]', $encoded);
        self::assertStringContainsString(RuntimeException::class, $encoded);
    }

    public function testTheMessageAndTheExtraFieldsAreRedacted(): void
    {
        $record = new RedactingProcessor()(new LogRecord(new DateTimeImmutable(), 'app', Level::Info, 'sent ' . self::JWT, [], ['url' => 'https://app/cb?code=abc']));

        self::assertSame('sent [redacted]', $record->message);
        self::assertSame(['url' => 'https://app/cb?code=[redacted]'], $record->extra);
    }

    public function testADateIsWrittenAsText(): void
    {
        $record = $this->process('at', ['at' => new DateTimeImmutable('2026-12-11T10:00:00.5+00:00')]);

        self::assertSame(['at' => '2026-12-11T10:00:00.500000+00:00'], $record->context);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function process(string $message, array $context): LogRecord
    {
        return new RedactingProcessor()(new LogRecord(new DateTimeImmutable(), 'security', Level::Info, $message, $context));
    }
}
