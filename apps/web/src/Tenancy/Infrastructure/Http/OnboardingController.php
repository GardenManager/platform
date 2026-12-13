<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Form\SignUpType;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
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
 * Where a user without a tenant lands. In a self sign-up cell, its button creates the personal organization and
 * tenant of the user and enters the tenant, as the login does by itself when it can; a refusal, such as an email that
 * is not verified, shows at the button. In an invite-only cell it only explains that an invitation is needed. A user
 * with a tenant goes to the landing page.
 */
#[AsController]
#[Route('/welcome', name: 'tenancy_onboarding', methods: ['GET', 'POST'])]
#[TenantLess(reason: 'A user without a tenant has no tenant to be in.')]
final readonly class OnboardingController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenancyApi $api,
        private LastUsedTenant $lastUsed,
        private Security $security,
        private UrlGeneratorInterface $urls,
        #[Autowire(param: 'tenancy.self_signup')]
        private bool $selfSignUp,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ([] !== $this->api->myTenants()->items) {
            return new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER);
        }
        if (!$this->selfSignUp) {
            return new Response($this->twig->render('tenancy/onboarding.html.twig', ['form' => null]));
        }

        $form = $this->forms->createNamed('sign_up', SignUpType::class);
        $signUp = function (): void {
            $this->api->signUp();
        };
        if ($this->submission->accepted($form, $request, $signUp)) {
            $tenant = $this->api->myTenants()->items[0] ?? null;
            $principalId = $this->security->getUser()?->getUserIdentifier();
            if (null === $tenant || null === $principalId) {
                return new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER);
            }
            $this->lastUsed->remember($principalId, $tenant->id);
            $session = $request->getSession();
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('success', new TranslatableMessage('sign_up.success', domain: 'tenancy'));
            }

            return new RedirectResponse($this->urls->generate('home_tenant', ['tenant' => (string) $tenant->id]), Response::HTTP_SEE_OTHER);
        }

        return new Response(
            $this->twig->render('tenancy/onboarding.html.twig', ['form' => $form->createView()]),
            $this->submission->status($form),
        );
    }
}
