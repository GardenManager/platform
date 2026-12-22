<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Tenancy\Application\Query\InvitationApi;
use GardenManager\Web\Tenancy\Application\View\InvitationState;
use GardenManager\Web\Tenancy\Application\View\PresentedInvitation;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Presents the token of an invitation to identity in the body of a request, so that no URL holds it.
 */
#[HandlesApiFailures(reason: 'A token that admits the user no more is what the page of the invitation shows, not a failure of the call; any other problem is thrown again.')]
final readonly class HttpInvitationApi implements InvitationApi
{
    private const string PREVIEW = 'v1/me/preview-invitation';
    private const string ACCEPT = 'v1/me/accept-invitation';

    private ApiClient $api;

    public function __construct(#[Target('identity.client')] HttpClientInterface $client)
    {
        $this->api = new ApiClient($client);
    }

    public function present(#[SensitiveParameter] string $token): PresentedInvitation
    {
        try {
            $answer = $this->api->request('POST', self::PREVIEW, ['json' => ['token' => $token]]);
        } catch (ApiProblemException $problem) {
            return PresentedInvitation::closed(InvitationState::ofProblem($problem->type()) ?? throw $problem);
        }
        $tenantId = self::tenantId($answer);
        $tenantName = $answer['tenantName'] ?? null;
        $inviterName = $answer['inviterName'] ?? null;
        $member = $answer['member'] ?? null;
        if (null === $tenantId || !is_string($tenantName) || (null !== $inviterName && !is_string($inviterName)) || !is_bool($member)) {
            throw ApiTransportFailed::unexpectedResponse('POST', self::PREVIEW, 200, 'that is not {tenantId, tenantName, inviterName, member}');
        }

        return PresentedInvitation::open($tenantId, $tenantName, $inviterName, $member);
    }

    public function accept(#[SensitiveParameter] string $token): ?Ulid
    {
        try {
            $answer = $this->api->request('POST', self::ACCEPT, ['json' => ['token' => $token]]);
        } catch (ApiProblemException $problem) {
            return null === InvitationState::ofProblem($problem->type()) ? throw $problem : null;
        }

        return self::tenantId($answer) ?? throw ApiTransportFailed::unexpectedResponse('POST', self::ACCEPT, 200, 'without the id of the tenant');
    }

    /**
     * @param array<string, mixed> $answer
     */
    private static function tenantId(array $answer): ?Ulid
    {
        $id = $answer['tenantId'] ?? null;

        return is_string($id) && Ulid::isValid($id, Ulid::FORMAT_BASE_32) ? Ulid::fromString($id) : null;
    }
}
