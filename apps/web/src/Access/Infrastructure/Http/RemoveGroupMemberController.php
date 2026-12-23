<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Infrastructure\Form\GroupMemberType;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Takes a user out of a group of the tenant of the URL.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}/members/{user}/remove', name: 'access_group_member_remove', requirements: ['group' => Requirement::ULID, 'user' => Requirement::UUID], methods: ['POST'])]
final readonly class RemoveGroupMemberController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private GroupAction $action,
        private GroupApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request, string $group, string $user): Response
    {
        $tenant = $this->tenant->get()->id;
        $remove = function () use ($tenant, $group, $user): void {
            $this->api->removeMember($tenant, Ulid::fromString($group), Uuid::fromString($user));
        };
        $done = $this->action->done($this->forms->createNamed(GroupMemberType::NAME, GroupMemberType::class), $request, $remove);

        return $this->pages->redirect(
            $request,
            $this->urls->generate('access_group', ['tenant' => (string) $tenant, 'group' => $group]),
            $done ? new TranslatableMessage('member.remove.success', domain: 'access') : null,
        );
    }
}
