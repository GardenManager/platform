<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Infrastructure\Form\GroupType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Creates a group of the tenant of the URL and shows it. The form shows only to a user who may manage the groups, as no
 * call of the API refuses it before it is sent.
 */
#[AsController]
#[Route('/t/{tenant}/groups/new', name: 'access_group_create', methods: ['GET', 'POST'])]
final readonly class CreateGroupController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private GroupApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
        private AccessPages $access,
        private UrlGeneratorInterface $urls,
        private TenantPermissions $permissions,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get()->id;
        $form = $this->forms->createNamed('group', GroupType::class, [GroupType::KEY => Uuid::v4()->toRfc4122()], ['creates' => true]);
        $created = null;
        $create = function (mixed $data) use ($tenant, &$created): Ulid {
            return $created = $this->api->create($tenant, GroupType::text($data, 'name'), GroupType::text($data, 'description'), GroupType::text($data, GroupType::KEY));
        };
        if ($this->submission->accepted($form, $request, $create) && $created instanceof Ulid) {
            return $this->access->redirect(
                $request,
                $this->urls->generate('access_group', ['tenant' => (string) $tenant, 'group' => (string) $created]),
                new TranslatableMessage('group.create.success', domain: 'access'),
            );
        }

        if (!$form->isSubmitted() && !$this->permissions->holds('can_manage_groups')) {
            throw new AccessDeniedHttpException('The user may not manage the groups of the tenant.');
        }

        return new Response($this->twig->render('access/group_create.html.twig', [
            'form' => $form->createView(),
            'list_url' => $this->pages->list(),
            'breadcrumbs' => $this->pages->breadcrumbs(page: new TranslatableMessage('group.create.title', domain: 'access')),
        ]), $this->submission->status($form));
    }
}
