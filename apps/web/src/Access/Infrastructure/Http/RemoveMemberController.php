<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Infrastructure\Form\RemoveMemberType;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;

/**
 * Removes a member from the tenant of the URL and returns to the members. Users who removed themselves land on the
 * landing page, which lists the tenants they have left, since the pages of the tenant refuse them.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}/remove', name: 'access_member_remove', requirements: ['user' => Requirement::UUID], methods: ['POST'])]
final readonly class RemoveMemberController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private AccessAction $action,
        private MemberApi $api,
        private CurrentTenant $tenant,
        private MemberPages $pages,
        private AccessPages $access,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request, string $user): Response
    {
        $tenant = $this->tenant->get();
        $remove = function () use ($tenant, $user): void {
            $this->api->remove($tenant->id, Uuid::fromString($user));
        };
        if (!$this->action->done($this->forms->createNamed(RemoveMemberType::NAME, RemoveMemberType::class), $request, $remove)) {
            return $this->access->redirect($request, $this->pages->whileMember($user, $this->access->url('access_member', ['user' => $user])));
        }

        return $this->pages->isSignedIn(Uuid::fromString($user))
            ? $this->access->redirect($request, $this->urls->generate('home_landing'), new TranslatableMessage('tenant_member.leave.success', ['tenant' => $tenant->name], 'access'))
            : $this->access->redirect($request, $this->pages->list(), new TranslatableMessage('tenant_member.remove.success', domain: 'access'));
    }
}
