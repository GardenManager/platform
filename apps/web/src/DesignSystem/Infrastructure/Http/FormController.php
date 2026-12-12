<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\DesignSystem\Infrastructure\Demo\DemoPlantType;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Twig\Environment;

/**
 * A form submitted to the demo list API inside the app shell: its violations show at their fields, or at the form when
 * they name no field; an accepted plant redirects with a toast. Development and tests only, without login.
 */
#[AsController]
#[When(env: 'dev')]
#[When(env: 'test')]
#[Route('/_components/form', name: 'design_system_form', methods: ['GET', 'POST'], env: ['dev', 'test'])]
#[TenantLess(reason: 'The component gallery of the dev and test environments belongs to no tenant.')]
final readonly class FormController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private UrlGeneratorInterface $urls,
        #[Target('design_system.demo.client')]
        private HttpClientInterface $client,
    ) {}

    public function __invoke(Request $request): Response
    {
        $form = $this->forms->createNamed('plant', DemoPlantType::class);
        $api = new ApiClient($this->client);
        if ($this->submission->accepted($form, $request, static fn(mixed $plant): array => $api->request('POST', 'v1/plants', ['json' => $plant]))) {
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('success', new TranslatableMessage('plant.create.success', domain: 'design_system'));
            }

            return new RedirectResponse($this->urls->generate('design_system_form'), Response::HTTP_SEE_OTHER);
        }

        return new Response(
            $this->twig->render('design_system/form.html.twig', ['form' => $form->createView()]),
            $this->submission->status($form),
        );
    }
}
