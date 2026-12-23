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
 * Sends an open invitation of the tenant of the URL again, with a new link, and returns to the page of the list it was on.
 */
#[AsController]
#[Route('/t/{tenant}/invitations/{invitation}/resend', name: 'access_invitation_resend', requirements: ['invitation' => Requirement::ULID], methods: ['POST'])]
final readonly class ResendInvitationController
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
        $resend = function (mixed $data) use ($tenant, $invitation): void {
            $this->api->resend($tenant, Ulid::fromString($invitation), GroupType::text($data, InvitationActionType::KEY));
        };
        $done = $this->action->done($this->forms->createNamed(InvitationActionType::NAME, InvitationActionType::class), $request, $resend);

        return $this->access->redirect($request, $this->pages->listOf($request), $done ? new TranslatableMessage('invitation.resend.success', domain: 'access') : null);
    }
}
