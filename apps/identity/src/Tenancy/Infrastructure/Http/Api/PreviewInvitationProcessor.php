<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Infrastructure\Http\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use GardenManager\Identity\Tenancy\Application\Dto\InvitationTokenInput;
use GardenManager\Identity\Tenancy\Application\Query\GetPresentedInvitationQuery;
use GardenManager\Identity\Tenancy\Domain\ValueObject\InvitationToken;
use GardenManager\Identity\Tenancy\Infrastructure\Tenancy\InvitedTenant;
use GardenManager\Platform\Api\Audit\ReadReport;
use GardenManager\Platform\Audit\Read\SensitiveReads;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Cqrs\Messenger\QueryBus;
use SensitiveParameter;
use Symfony\Component\Uid\Ulid;

/**
 * POST /v1/me/preview-invitation: what the token of an invitation invites its principal to; nothing changes, and the
 * audit log of its tenant records who saw it.
 *
 * @implements ProcessorInterface<InvitationTokenInput, PresentedInvitationResource>
 */
final readonly class PreviewInvitationProcessor implements ProcessorInterface
{
    public function __construct(
        private InvitedTenant $tenant,
        private QueryBus $queries,
        private CurrentPrincipal $principal,
        private SensitiveReads $reads,
    ) {}

    public function process(#[SensitiveParameter] mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PresentedInvitationResource
    {
        $principal = $this->principal->get();
        $hash = InvitationToken::presented($data->token)->hash();

        return $this->tenant->run($principal, $hash, function (Ulid $tenantId) use ($principal, $hash): PresentedInvitationResource {
            $invitation = $this->queries->ask(new GetPresentedInvitationQuery($principal, $tenantId, $hash));
            $this->reads->record(new ReadReport([$invitation->invitationId], resourceId: $invitation->invitationId));

            return PresentedInvitationResource::fromView($invitation);
        });
    }
}
