<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Infrastructure\Form\RoleType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Creates a role of the tenant of the URL and shows it. The form shows only to a user who may manage the roles, as no call
 * of the API refuses it before it is sent.
 */
#[AsController]
#[Route('/t/{tenant}/roles/new', name: 'access_role_create', methods: ['GET', 'POST'])]
final readonly class CreateRoleController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private RolePages $pages,
        private AccessPages $access,
        private TenantPermissions $permissions,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get()->id;
        $form = $this->forms->createNamed('role', RoleType::class, [RoleType::KEY => Uuid::v4()->toRfc4122()], ['creates' => true]);
        $created = null;
        $create = function (mixed $data) use ($tenant, &$created): Ulid {
            return $created = $this->api->create($tenant, RoleType::text($data, 'name'), RoleType::permissions($data), RoleType::text($data, RoleType::KEY));
        };
        if ($this->submission->accepted($form, $request, $create) && $created instanceof Ulid) {
            return $this->access->redirect(
                $request,
                $this->access->url('access_role', ['role' => (string) $created]),
                new TranslatableMessage('role.create.success', domain: 'access'),
            );
        }
        if (!$form->isSubmitted() && !$this->permissions->holds('can_manage_roles')) {
            throw new AccessDeniedHttpException('The user may not manage the roles of the tenant.');
        }

        return new Response($this->twig->render('access/role_create.html.twig', [
            'form' => $form->createView(),
            'list_url' => $this->pages->list(),
            'breadcrumbs' => $this->pages->breadcrumbs(page: new TranslatableMessage('role.create.title', domain: 'access')),
        ]), $this->submission->status($form));
    }
}
