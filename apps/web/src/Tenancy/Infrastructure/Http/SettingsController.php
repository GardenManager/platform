<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\DesignSystem\Application\View\SavedVersion;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Form\LeaveTenantType;
use GardenManager\Web\Tenancy\Infrastructure\Form\NameAndKeyType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Environment;

/**
 * The settings of the tenant of the URL: its name, and the membership of the user, which they end there. The form posts to the URL of its own tenant, so each tab renames
 * the tenant it shows. A name that someone else gave the tenant since the form was rendered stays, and the form then shows
 * it beside the entered one.
 */
#[AsController]
#[Route('/t/{tenant}/settings', name: 'tenancy_settings', methods: ['GET', 'POST'])]
final readonly class SettingsController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenancyApi $api,
        private CurrentTenant $tenant,
        private MyMembership $membership,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $shown = $this->api->tenant($tenant->id);
        $form = $this->forms->createNamed('tenant', NameAndKeyType::class, ['name' => $shown->name, SavedVersion::FIELD => $shown->etag], [
            'name_label' => new TranslatableMessage('tenant.name.label', domain: 'tenancy'),
        ]);
        $rename = function (mixed $data) use ($tenant): void {
            $this->api->renameTenant($tenant->id, Fields::version($data), Fields::name($data));
        };
        if ($this->submission->accepted($form, $request, $rename)) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('success', new TranslatableMessage('tenant.rename.success', domain: 'tenancy'));
            }

            return new RedirectResponse($this->urls->generate('tenancy_settings', ['tenant' => (string) $tenant->id]), Response::HTTP_SEE_OTHER);
        }

        $saved = function () use ($tenant): SavedVersion {
            $current = $this->api->tenant($tenant->id);

            return new SavedVersion($current->etag, ['name' => $current->name]);
        };

        return new Response($this->twig->render('tenancy/settings.html.twig', [
            'form' => $this->submission->view($form, $saved),
            'tenant' => $tenant,
            'exit' => $this->membership->exit()->value,
            'leave_form' => $this->forms->createNamed(LeaveTenantType::NAME, LeaveTenantType::class)->createView(),
            'breadcrumbs' => [
                new Breadcrumb(new TranslatableMessage('breadcrumb.tenant', ['name' => $tenant->name], 'tenancy'), $this->urls->generate('home_tenant', ['tenant' => (string) $tenant->id])),
                new Breadcrumb(new TranslatableMessage('settings.title', domain: 'tenancy')),
            ],
        ]), $this->submission->status($form));
    }
}
