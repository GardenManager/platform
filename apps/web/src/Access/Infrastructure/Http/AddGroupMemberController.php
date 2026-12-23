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
 * Puts a member of the tenant of the URL into the group, and returns to the page of the candidates it was chosen from.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}/members/{user}/add', name: 'access_group_member_add', requirements: ['group' => Requirement::ULID, 'user' => Requirement::UUID], methods: ['POST'])]
final readonly class AddGroupMemberController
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
        $add = function () use ($tenant, $group, $user): void {
            $this->api->addMember($tenant, Ulid::fromString($group), Uuid::fromString($user));
        };
        $done = $this->action->done($this->forms->createNamed(GroupMemberType::NAME, GroupMemberType::class), $request, $add);
        $cursor = $request->query->all()['cursor'] ?? null;

        return $this->pages->redirect(
            $request,
            $this->urls->generate('access_group_candidates', ['tenant' => (string) $tenant, 'group' => $group, ...(is_string($cursor) && '' !== $cursor ? ['cursor' => $cursor] : [])]),
            $done ? new TranslatableMessage('member.add.success', domain: 'access') : null,
        );
    }
}
