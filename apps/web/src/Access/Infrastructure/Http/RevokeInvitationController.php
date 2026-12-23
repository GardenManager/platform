<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\TenantInvitationApi;
use GardenManager\Web\Access\Infrastructure\Form\GroupType;
use GardenManager\Web\Access\Infrastructure\Form\InvitationActionType;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;

/**
 * Revokes an open invitation of the tenant of the URL and returns to the page of the list it was on.
 */
#[AsController]
#[Route('/t/{tenant}/invitations/{invitation}/revoke', name: 'access_invitation_revoke', requirements: ['invitation' => Requirement::ULID], methods: ['POST'])]
final readonly class RevokeInvitationController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private AccessAction $action,
        private TenantInvitationApi $api,
        private CurrentTenant $tenant,
        private InvitationPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $invitation): Response
    {
        $tenant = $this->tenant->get()->id;
        $revoke = function (mixed $data) use ($tenant, $invitation): void {
            $this->api->revoke($tenant, Ulid::fromString($invitation), GroupType::text($data, InvitationActionType::KEY));
        };
        $done = $this->action->done($this->forms->createNamed(InvitationActionType::NAME, InvitationActionType::class), $request, $revoke);

        return $this->access->redirect($request, $this->pages->listOf($request), $done ? new TranslatableMessage('invitation.revoke.success', domain: 'access') : null);
    }
}
