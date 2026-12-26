<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use GardenManager\Web\Tenancy\Infrastructure\Form\DeleteTenantType;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * Deletes the tenant of the URL for an admin of its organization, who types its name, and goes to the landing page, which
 * shows the tenant as being deleted until its workflow removed it.
 */
#[AsController]
#[Route('/t/{tenant}/delete', name: 'tenancy_delete', methods: ['GET', 'POST'])]
final readonly class DeleteTenantController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenancyApi $api,
        private CurrentTenant $tenant,
        private TenantPermissions $permissions,
        private MyMembership $membership,
        private LastUsedTenant $lastUsed,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $form = $this->forms->createNamed(DeleteTenantType::NAME, DeleteTenantType::class);
        $delete = function (mixed $data) use ($tenant): void {
            $this->api->deleteTenant($this->api->tenant($tenant->id)->organizationId, $tenant->id, Fields::name($data));
        };
        if ($this->submission->accepted($form, $request, $delete)) {
            $this->lastUsed->forget($this->membership->userId(), $tenant->id);
            ReportTenantSwitch::cancel($request);
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('success', new TranslatableMessage('delete.success', ['tenant' => $tenant->name], 'tenancy'));
            }

            return new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER);
        }
        if (!$form->isSubmitted() && !$this->permissions->holds('can_delete_tenant')) {
            throw new AccessDeniedHttpException('The user may not delete the tenant.');
        }

        $parameters = ['tenant' => (string) $tenant->id];

        return new Response($this->twig->render('tenancy/tenant_delete.html.twig', [
            'form' => $form->createView(),
            'tenant' => $tenant,
            'breadcrumbs' => [
                new Breadcrumb(new TranslatableMessage('breadcrumb.tenant', ['name' => $tenant->name], 'tenancy'), $this->urls->generate('home_tenant', $parameters)),
                new Breadcrumb(new TranslatableMessage('settings.title', domain: 'tenancy'), $this->urls->generate('tenancy_settings', $parameters)),
                new Breadcrumb(new TranslatableMessage('delete.title', domain: 'tenancy')),
            ],
        ]), $this->submission->status($form));
    }
}
