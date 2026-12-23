<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Infrastructure\Form\ConfirmedDeletionType;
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

/**
 * Deletes a group of the tenant of the URL, with its members and roles only when the dialog told the user of
 * them.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}/delete', name: 'access_group_delete', requirements: ['group' => Requirement::ULID], methods: ['POST'])]
final readonly class DeleteGroupController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private AccessAction $action,
        private GroupApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private AccessPages $access,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request, string $group): Response
    {
        $tenant = $this->tenant->get()->id;
        $delete = function (mixed $data) use ($tenant, $group): void {
            $this->api->delete($tenant, Ulid::fromString($group), ConfirmedDeletionType::confirmed($data));
        };

        return $this->action->done($this->forms->createNamed('delete_group', ConfirmedDeletionType::class), $request, $delete)
            ? $this->access->redirect($request, $this->access->stillAllowed('can_manage_groups', $this->pages->list()), new TranslatableMessage('group.delete.success', domain: 'access'))
            : $this->access->redirect($request, $this->urls->generate('access_group', ['tenant' => (string) $tenant, 'group' => $group]));
    }
}
