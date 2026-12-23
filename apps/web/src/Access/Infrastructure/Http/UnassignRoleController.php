<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Infrastructure\Form\RoleAssignmentType;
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
 * Takes a role back from a member or a group of the tenant of the URL, and returns to the page of the role, or with
 * from=assignee to that of the member or the group.
 */
#[AsController]
#[Route('/t/{tenant}/roles/{role}/members/{user}/unassign', name: 'access_role_member_unassign', requirements: ['role' => Requirement::ULID, 'user' => Requirement::UUID], methods: ['POST'])]
#[Route('/t/{tenant}/roles/{role}/groups/{group}/unassign', name: 'access_role_group_unassign', requirements: ['role' => Requirement::ULID, 'group' => Requirement::ULID], methods: ['POST'])]
final readonly class UnassignRoleController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private AccessAction $action,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private AccessPages $access,
        private MemberPages $members,
    ) {}

    public function __invoke(Request $request, string $role, ?string $user = null, ?string $group = null): Response
    {
        $assignee = new AssigneeOfRoute($user, $group);
        $unassign = function () use ($role, $assignee): void {
            $this->api->unassign($this->tenant->get()->id, Ulid::fromString($role), $assignee->id());
        };
        $done = $this->action->done($this->forms->createNamed(RoleAssignmentType::NAME, RoleAssignmentType::class), $request, $unassign);
        [$route, $parameters, $permission] = AssigneeOfRoute::isOrigin($request) ? $assignee->page() : ['access_role', ['role' => $role], 'can_manage_roles'];
        $url = $this->access->stillAllowed($permission, $this->access->url($route, $parameters));

        return $this->access->redirect(
            $request,
            !$done && null !== $user && AssigneeOfRoute::isOrigin($request) ? $this->members->whileMember($user, $url) : $url,
            $done ? new TranslatableMessage('assignment.unassign.success', domain: 'access') : null,
        );
    }
}
