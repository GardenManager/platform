<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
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
 * A group of the tenant of the URL with its roles and its members, and the dialog that deletes it. Past the last member of a later page
 * it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}', name: 'access_group', requirements: ['group' => Requirement::ULID], methods: ['GET'])]
final readonly class GroupController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private GroupApi $api,
        private RoleApi $roles,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $group): Response
    {
        $tenant = $this->tenant->get();
        $shown = $this->api->group($tenant->id, Ulid::fromString($group));
        $cursor = AccessPages::cursor($request);
        if (null !== $cursor && [] === $this->api->members($tenant->id, $shown->id, $cursor)->items) {
            return $this->access->redirect($request, $this->pages->group($shown));
        }

        $roles = $this->roles->ofGroup($tenant->id, $shown->id);

        return new Response($this->twig->render('access/group.html.twig', [
            'roles' => $roles,
            'tenant' => $tenant,
            'group' => $shown,
            'delete_form' => $this->forms->createNamed('delete_group', ConfirmedDeletionType::class, ['confirmed' => $shown->memberCount > 0 || [] !== $roles ? ConfirmedDeletionType::CONFIRMED : ''])->createView(),
            'breadcrumbs' => $this->pages->breadcrumbs($shown),
        ]));
    }
}
