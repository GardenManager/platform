<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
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
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Creates an organization, then asks for its first tenant.
 */
#[AsController]
#[Route('/organizations/new', name: 'tenancy_organization_create', methods: ['GET', 'POST'])]
#[TenantLess(reason: 'An organization owns tenants and belongs to none.')]
final readonly class CreateOrganizationController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenancyApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $form = $this->forms->createNamed('organization', NameAndKeyType::class, ['idempotencyKey' => Uuid::v4()->toRfc4122()], [
            'name_label' => new TranslatableMessage('organization.name.label', domain: 'tenancy'),
            'name_help' => new TranslatableMessage('organization.name.help', domain: 'tenancy'),
            'idempotent' => true,
        ]);
        $created = null;
        $create = function (mixed $data) use (&$created): Ulid {
            return $created = $this->api->createOrganization(Fields::name($data), Fields::idempotencyKey($data));
        };
        if ($this->submission->accepted($form, $request, $create) && $created instanceof Ulid) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('success', new TranslatableMessage('organization.create.success', domain: 'tenancy'));
            }

            return new RedirectResponse($this->urls->generate('tenancy_tenant_create', ['organizationId' => (string) $created]), Response::HTTP_SEE_OTHER);
        }

        return new Response($this->twig->render('tenancy/organization_create.html.twig', [
            'form' => $form->createView(),
            'breadcrumbs' => [
                new Breadcrumb(new TranslatableMessage('breadcrumb.home', domain: 'tenancy'), $this->urls->generate('home_landing')),
                new Breadcrumb(new TranslatableMessage('organization.create.title', domain: 'tenancy')),
            ],
        ]), $this->submission->status($form));
    }
}
