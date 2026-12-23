<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;

/**
 * Makes the owner a member of the tenant of the URL and returns to the page of the member. Users who demoted themselves
 * go to a page that they still may see.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}/demote', name: 'access_member_demote', requirements: ['user' => Requirement::UUID], methods: ['POST'])]
final readonly class DemoteOwnerController
{
    public function __construct(
        private AccessAction $action,
        private MemberApi $api,
        private CurrentTenant $tenant,
        private MemberPages $pages,
        private MemberPage $page,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $user): Response
    {
        $tenant = $this->tenant->get();
        $userId = Uuid::fromString($user);
        $page = $this->access->url('access_member', ['user' => $user]);
        if (!$this->action->done($this->page->demotion(), $request, fn() => $this->api->demote($tenant->id, $userId))) {
            return $this->access->redirect($request, $this->pages->whileMember($user, $page));
        }

        return $this->pages->isSignedIn($userId)
            ? $this->access->redirect($request, $this->access->stillAllowed('can_view_members', $page), new TranslatableMessage('owner.step_down.success', ['tenant' => $tenant->name], 'access'))
            : $this->access->redirect($request, $page, new TranslatableMessage('owner.demote.success', domain: 'access'));
    }
}
