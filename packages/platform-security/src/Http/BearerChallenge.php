<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Http;

use GardenManager\Platform\Api\Http\Problem;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Answers a request to a service API without a valid access token: 401 with the problem type "unauthenticated" and
 * the RFC 6750 challenge. As the entry point it answers a request without a token, as the failure handler of the
 * access_token authenticator one whose token was refused, whose reason goes to the log only.
 */
final readonly class BearerChallenge implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
    public const string TYPE = 'unauthenticated';
    public const string TITLE = 'Unauthenticated';

    public function __construct(
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return new Problem(401, self::TYPE, self::TITLE, 'The request carries no bearer access token.', headers: [
            'WWW-Authenticate' => 'Bearer',
        ])->toResponse();
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $this->logger->info('An access token was refused: {reason}', [
            'reason' => ($exception->getPrevious() ?? $exception)->getMessage(),
        ]);

        return new Problem(401, self::TYPE, self::TITLE, 'The access token is not valid.', headers: [
            'WWW-Authenticate' => 'Bearer error="invalid_token"',
        ])->toResponse();
    }
}
