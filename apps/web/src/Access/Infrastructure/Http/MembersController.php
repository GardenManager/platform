<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Infrastructure\Form\MemberSearchType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The members of the tenant of the URL, or those that the search of the query finds. The page reads the page of the table
 * first, so that a search identity refuses shows at its field. Past the last member of a later page it starts again at
 * the first.
 */
#[AsController]
#[Route('/t/{tenant}/members', name: 'access_members', methods: ['GET'])]
final readonly class MembersController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private MemberApi $api,
        private CurrentTenant $tenant,
        private MemberPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $form = $this->forms->createNamed('', MemberSearchType::class);
        // handleRequest() submits a form without a name only when the query holds one of its fields.
        if (!$request->query->has(MemberSearchType::FIELD)) {
            $form->submit([]);
        }
        $cursor = AccessPages::cursor($request);
        $past = false;
        $listed = $this->submission->accepted($form, $request, function (mixed $data) use ($tenant, $cursor, &$past): void {
            $members = $this->api->members($tenant->id, $cursor, MemberSearchType::search($data));
            $past = null !== $cursor && [] === $members->items;
        });
        $search = $listed ? MemberSearchType::search($form->getData()) : null;
        $searched = null === $search ? [] : [MemberSearchType::FIELD => $search];
        if ($past) {
            return $this->access->redirect($request, $this->access->url('access_members', $searched));
        }

        return new Response($this->twig->render('access/members.html.twig', [
            'tenant' => $tenant,
            'form' => $form->createView(),
            'url' => $this->pages->list(),
            'queried' => [] !== $request->query->all(),
            'parameters' => $listed ? ['tenant' => (string) $tenant->id, ...$searched] : null,
            'breadcrumbs' => $this->pages->breadcrumbs(),
        ]), $listed ? Response::HTTP_OK : $this->submission->status($form));
    }
}
