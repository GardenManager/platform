<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Infrastructure\Form\ConfirmedDeletionType;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;

/**
 * A role of the tenant of the URL with its permissions and the members and groups it is assigned to, and the dialog that
 * deletes it, which names the first of them. Past the last assignee of a later page it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/roles/{role}', name: 'access_role', requirements: ['role' => Requirement::ULID], methods: ['GET'])]
final readonly class RoleController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private RolePages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $role): Response
    {
        $tenant = $this->tenant->get();
        $shown = $this->api->role($tenant->id, Ulid::fromString($role));
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->assignees($tenant->id, $shown->named->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->role($shown));
        }
        $assignees = $this->api->assignees($tenant->id, $shown->named->id);

        return new Response($this->twig->render('access/role.html.twig', [
            'tenant' => $tenant,
            'role' => $shown,
            'assignees' => $assignees,
            'delete_form' => $this->forms->createNamed('delete_role', ConfirmedDeletionType::class, ['confirmed' => $assignees->total() > 0 ? ConfirmedDeletionType::CONFIRMED : ''])->createView(),
            'breadcrumbs' => $this->pages->breadcrumbs($shown),
        ]));
    }
}
