<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Infrastructure\Form\LeaveTenantType;
use GardenManager\Web\Tenancy\Infrastructure\Session\LastUsedTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Ends the membership of the signed-in user in the tenant of the URL and goes to the landing page, which lists the
 * tenants they still have. The next login does not enter the tenant they left. A refusal is a toast on the settings.
 */
#[AsController]
#[Route('/t/{tenant}/leave', name: 'tenancy_leave', methods: ['POST'])]
final readonly class LeaveTenantController
{
    public function __construct(
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenancyApi $api,
        private CurrentTenant $tenant,
        private MyMembership $membership,
        private LastUsedTenant $lastUsed,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $form = $this->forms->createNamed(LeaveTenantType::NAME, LeaveTenantType::class);
        $leave = function () use ($tenant): void {
            $this->api->leaveTenant($tenant->id);
        };
        if (!$this->submission->accepted($form, $request, $leave)) {
            if (!$form->isSubmitted() || count($form->getErrors(true)) > 0) {
                self::toast($request, 'error', new TranslatableMessage('leave.refused', domain: 'tenancy'));
            }

            return new RedirectResponse($this->urls->generate('tenancy_settings', ['tenant' => (string) $tenant->id]), Response::HTTP_SEE_OTHER);
        }

        $this->lastUsed->forget($this->membership->userId(), $tenant->id);
        ReportTenantSwitch::cancel($request);
        self::toast($request, 'success', new TranslatableMessage('leave.success', ['tenant' => $tenant->name], 'tenancy'));

        return new RedirectResponse($this->urls->generate('home_landing'), Response::HTTP_SEE_OTHER);
    }

    private static function toast(Request $request, string $type, TranslatableMessage $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }
}
