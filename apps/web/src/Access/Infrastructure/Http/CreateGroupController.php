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
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;

/**
 * Creates a group of the tenant of the URL and shows it.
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
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get()->id;
        $form = $this->forms->createNamed('group', GroupType::class);
        $created = null;
        $create = function (mixed $data) use ($tenant, &$created): Ulid {
            return $created = $this->api->create($tenant, GroupType::text($data, 'name'), GroupType::text($data, 'description'));
        };
        if ($this->submission->accepted($form, $request, $create) && $created instanceof Ulid) {
            return $this->pages->redirect(
                $request,
                $this->urls->generate('access_group', ['tenant' => (string) $tenant, 'group' => (string) $created]),
                new TranslatableMessage('group.create.success', domain: 'access'),
            );
        }

        return new Response($this->twig->render('access/group_create.html.twig', [
            'form' => $form->createView(),
            'list_url' => $this->pages->list(),
            'breadcrumbs' => $this->pages->breadcrumbs(page: new TranslatableMessage('group.create.title', domain: 'access')),
        ]), $this->submission->status($form));
    }
}
