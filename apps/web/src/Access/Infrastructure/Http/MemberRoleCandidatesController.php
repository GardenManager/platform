<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The roles of the tenant of the URL that are not assigned to the member itself, to assign them. Past the last one of a
 * later page it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}/roles/assign', name: 'access_member_role_candidates', requirements: ['user' => Requirement::UUID], methods: ['GET'])]
final readonly class MemberRoleCandidatesController
{
    public function __construct(
        private Environment $twig,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private MemberPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $user): Response
    {
        $tenant = $this->tenant->get();
        $member = $this->pages->get($user);
        $person = $member->member->person;
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->unassigned($tenant->id, $person->userId, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->url('access_member_role_candidates', $member));
        }

        return new Response($this->twig->render('access/role_candidates.html.twig', [
            'assignee' => $person->name(),
            'parameters' => ['tenant' => (string) $tenant->id, 'user' => $person->userId->toRfc4122()],
            'done' => new TranslatableMessage('assignment.done.member', domain: 'access'),
            'done_url' => $this->pages->member($member),
            'breadcrumbs' => $this->pages->breadcrumbs($member, new TranslatableMessage('assignment.role.title', domain: 'access')),
        ]));
    }
}
