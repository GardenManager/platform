<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\Role;
use GardenManager\Web\Access\Infrastructure\Form\RoleType;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\DesignSystem\Application\View\SavedVersion;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;

/**
 * Changes the name and the permissions of a role of the tenant of the URL. A role that someone else changed since the form
 * was rendered keeps their values, which the form then shows beside the entered ones. A default role has no such page.
 */
#[AsController]
#[Route('/t/{tenant}/roles/{role}/edit', name: 'access_role_edit', requirements: ['role' => Requirement::ULID], methods: ['GET', 'POST'])]
final readonly class EditRoleController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private RoleApi $api,
        private CurrentTenant $tenant,
        private RolePages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $role): Response
    {
        $tenant = $this->tenant->get()->id;
        $shown = $this->api->role($tenant, Ulid::fromString($role));
        if ($shown->isLocked()) {
            throw new NotFoundHttpException('A default role is not changed.');
        }
        $form = $this->forms->createNamed('role', RoleType::class, [...self::values($shown), SavedVersion::FIELD => $shown->etag], ['creates' => false]);
        $change = function (mixed $data) use ($tenant, $shown): void {
            $this->api->change($tenant, $shown->named->id, RoleType::text($data, SavedVersion::FIELD), RoleType::text($data, 'name'), RoleType::permissions($data));
        };
        if ($this->submission->accepted($form, $request, $change)) {
            return $this->access->redirect($request, $this->access->stillAllowed('can_manage_roles', $this->pages->role($shown)), new TranslatableMessage('role.edit.success', domain: 'access'));
        }
        $saved = function () use ($tenant, $shown): SavedVersion {
            $current = $this->api->role($tenant, $shown->named->id);

            return new SavedVersion($current->etag, self::values($current));
        };

        return new Response($this->twig->render('access/role_edit.html.twig', [
            'form' => $this->submission->view($form, $saved),
            'role_url' => $this->pages->role($shown),
            'breadcrumbs' => $this->pages->breadcrumbs($shown, new TranslatableMessage('role.edit.title', domain: 'access')),
        ]), $this->submission->status($form));
    }

    /**
     * @return array<string, string|bool> the values of the fields of RoleType
     */
    private static function values(Role $role): array
    {
        $values = ['name' => $role->named->name ?? ''];
        foreach (AccessTexts::ROLE_PERMISSIONS as $permission) {
            $values[$permission] = in_array($permission, $role->permissions, true);
        }

        return $values;
    }
}
