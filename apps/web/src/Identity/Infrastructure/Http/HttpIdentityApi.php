<?php

declare(strict_types=1);

namespace GardenManager\Web\Identity\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use GardenManager\Web\Identity\Application\View\CurrentUser;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls identity through its scoped client, which carries the access token of the session and the trace context.
 */
final readonly class HttpIdentityApi implements IdentityApi
{
    private ApiClient $api;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new ApiClient($client);
    }

    public function me(): CurrentUser
    {
        return $this->user('GET', 'v1/me');
    }

    public function startSession(): CurrentUser
    {
        return $this->user('POST', 'v1/me/session');
    }

    public function renewSession(): CurrentUser
    {
        return $this->user('PUT', 'v1/me/session');
    }

    public function endSession(): void
    {
        $this->api->request('DELETE', 'v1/me/session');
    }

    public function endSessionOf(#[SensitiveParameter] string $accessToken): void
    {
        $this->api->request('DELETE', 'v1/me/session', ['auth_bearer' => $accessToken]);
    }

    private function user(string $method, string $path): CurrentUser
    {
        $user = $this->api->request($method, $path);
        $principalId = $user['principalId'] ?? null;
        $displayName = $user['displayName'] ?? null;
        $email = $user['email'] ?? null;
        if (!is_string($principalId) || '' === $principalId || (null !== $displayName && !is_string($displayName)) || (null !== $email && !is_string($email))) {
            throw ApiTransportFailed::unexpectedResponse($method, $path, 200, 'with a body that is not a user record');
        }

        return new CurrentUser($principalId, $displayName, $email);
    }
}
