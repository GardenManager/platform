<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\TenantInvitationApi;
use GardenManager\Web\Access\Infrastructure\Form\InvitationFilterType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * The open invitations of the tenant of the URL, or the closed ones that the query asks for. The page reads the page of
 * the table first; past the last invitation of a later page it starts again at the first.
 */
#[AsController]
#[Route('/t/{tenant}/invitations', name: 'access_invitations', methods: ['GET'])]
final readonly class InvitationsController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenantInvitationApi $api,
        private CurrentTenant $tenant,
        private InvitationPages $pages,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $form = $this->forms->createNamed('', InvitationFilterType::class);
        // handleRequest() submits a form without a name only when the query holds one of its fields.
        if (!$request->query->has(InvitationFilterType::FIELD)) {
            $form->submit([]);
        }
        $cursor = AccessPages::cursor($request);
        $past = false;
        $listed = $this->submission->accepted($form, $request, function (mixed $data) use ($tenant, $cursor, &$past): void {
            $invitations = $this->api->invitations($tenant->id, InvitationFilterType::state($data), $cursor);
            $past = null !== $cursor && [] === $invitations->items;
        });
        $state = InvitationFilterType::state($form->getData());
        if ($past) {
            return $this->access->redirect($request, $this->pages->list([InvitationFilterType::FIELD => $state]));
        }

        return new Response($this->twig->render('access/invitations.html.twig', [
            'tenant' => $tenant,
            'form' => $form->createView(),
            'url' => $this->pages->list(),
            'parameters' => $listed ? ['tenant' => (string) $tenant->id, 'state' => $state] : null,
            'breadcrumbs' => $this->pages->breadcrumbs(),
        ]), $listed ? Response::HTTP_OK : $this->submission->status($form));
    }
}
