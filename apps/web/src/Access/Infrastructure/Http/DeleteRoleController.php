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
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;

/**
 * Deletes a role of the tenant of the URL, with its assignments only when the dialog told the user of them.
 */
#[AsController]
#[Route('/t/{tenant}/roles/{role}/delete', name: 'access_role_delete', requirements: ['role' => Requirement::ULID], methods: ['POST'])]
final readonly class DeleteRoleController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private AccessAction $action,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $role): Response
    {
        $tenant = $this->tenant->get()->id;
        $delete = function (mixed $data) use ($tenant, $role): void {
            $this->api->delete($tenant, Ulid::fromString($role), ConfirmedDeletionType::confirmed($data));
        };

        return $this->action->done($this->forms->createNamed('delete_role', ConfirmedDeletionType::class), $request, $delete)
            ? $this->access->redirect($request, $this->access->stillAllowed('can_manage_roles', $this->access->url('access_roles')), new TranslatableMessage('role.delete.success', domain: 'access'))
            : $this->access->redirect($request, $this->access->url('access_role', ['role' => $role]));
    }
}
