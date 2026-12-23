<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Infrastructure\Form\GroupType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;

/**
 * Changes the name and the description of a group of the tenant of the URL.
 */
#[AsController]
#[Route('/t/{tenant}/groups/{group}/edit', name: 'access_group_edit', requirements: ['group' => Requirement::ULID], methods: ['GET', 'POST'])]
final readonly class EditGroupController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private GroupApi $api,
        private CurrentTenant $tenant,
        private GroupPages $pages,
    ) {}

    public function __invoke(Request $request, string $group): Response
    {
        $tenant = $this->tenant->get()->id;
        $shown = $this->api->group($tenant, Ulid::fromString($group));
        $form = $this->forms->createNamed('group', GroupType::class, ['name' => $shown->name, 'description' => $shown->description]);
        $change = function (mixed $data) use ($tenant, $shown): void {
            $this->api->change($tenant, $shown->id, GroupType::text($data, 'name'), GroupType::text($data, 'description'));
        };
        if ($this->submission->accepted($form, $request, $change)) {
            return $this->pages->redirect($request, $this->pages->group($shown), new TranslatableMessage('group.edit.success', domain: 'access'));
        }

        return new Response($this->twig->render('access/group_edit.html.twig', [
            'form' => $form->createView(),
            'group_url' => $this->pages->group($shown),
            'breadcrumbs' => $this->pages->breadcrumbs($shown, new TranslatableMessage('group.edit.title', domain: 'access')),
        ]), $this->submission->status($form));
    }
}
