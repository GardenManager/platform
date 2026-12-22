<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\Tenancy\Attribute\TenantLess;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Identity\Application\Query\IdentityApi;
use GardenManager\Web\Tenancy\Application\Query\InvitationApi;
use GardenManager\Web\Tenancy\Application\View\InvitationState;
use GardenManager\Web\Tenancy\Application\View\PresentedInvitation;
use GardenManager\Web\Tenancy\Infrastructure\Form\AcceptInvitationType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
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
 * Where the link of an invitation leads, with or without a login. The link carries the token in its query; the page
 * moves it into InvitationCookie and redirects to its URL without the query, which the login returns to and which no
 * other page, log or provider learns a token from. A visitor signs in first. A signed-in user sees who invites them to
 * which tenant and joins it with the button, since opening a link, as a mail scanner does, must accept nothing; or they
 * see what became of the invitation.
 */
#[AsController]
#[Route(InvitationCookie::PATH, name: 'tenancy_invitation', methods: ['GET', 'POST'])]
#[TenantLess(reason: 'Whoever opens an invitation is no member of its tenant yet.')]
final readonly class InvitationController
{
    /** The form of a token; anything else is no invitation. */
    private const string TOKEN = '/^[A-Za-z0-9_-]{1,128}$/D';

    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private InvitationApi $api,
        private IdentityApi $identity,
        private InvitationCookie $cookie,
        private Security $security,
        private UrlGeneratorInterface $urls,
    ) {}

    public function __invoke(Request $request): Response
    {
        if ($request->query->has('token')) {
            return $this->keepToken($request->query->all()['token'] ?? null);
        }
        $token = $this->cookie->token($request);
        if (null === $this->security->getUser()) {
            return match (true) {
                $request->isMethod('POST') => $this->redirect('tenancy_invitation'),
                null === $token => $this->page(PresentedInvitation::closed(InvitationState::Unknown)),
                default => new Response($this->twig->render('tenancy/invitation_sign_in.html.twig')),
            };
        }
        if (null === $token) {
            return $this->page(PresentedInvitation::closed(InvitationState::Unknown));
        }

        $mark = $this->cookie->mark($token);
        $form = $this->forms->createNamed('accept_invitation', AcceptInvitationType::class, ['invitation' => $mark]);
        $tenantId = null;
        // Another tab may have opened another link since: then the page shows that invitation, and nothing is accepted.
        $accept = function (array $data) use ($token, $mark, $request, &$tenantId): void {
            $shown = $data['invitation'] ?? null;
            if (is_string($shown) && hash_equals($mark, $shown)) {
                $tenantId = $this->api->accept($token);
            } else {
                self::flash($request, 'info', new TranslatableMessage('invitation.accept.replaced', domain: 'tenancy'));
            }
        };
        if ($this->submission->accepted($form, $request, $accept)) {
            return null === $tenantId ? $this->redirect('tenancy_invitation') : $this->enter((string) $tenantId, $request);
        }

        return $this->page($this->api->present($token), $form->createView(), $form->isSubmitted() ? $this->submission->status($form) : null);
    }

    private function keepToken(mixed $token): Response
    {
        $response = $this->redirect('tenancy_invitation');
        if (is_string($token) && 1 === preg_match(self::TOKEN, $token)) {
            $this->cookie->keep($response, $token);
        } else {
            $this->cookie->forget($response);
        }
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function enter(string $tenantId, Request $request): Response
    {
        self::flash($request, 'success', new TranslatableMessage('invitation.accept.success', domain: 'tenancy'));
        $response = $this->redirect('home_tenant', ['tenant' => $tenantId]);
        $this->cookie->forget($response);

        return $response;
    }

    private static function flash(Request $request, string $type, TranslatableMessage $message): void
    {
        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }

    private function page(PresentedInvitation $invitation, ?FormView $form = null, ?int $status = null): Response
    {
        $signedIn = null !== $this->security->getUser();

        return new Response($this->twig->render('tenancy/invitation.html.twig', [
            'layout' => $signedIn ? 'tenancy/layout.html.twig' : 'error/layout.html.twig',
            'title' => $invitation->state->title($invitation->tenantName),
            'message' => $invitation->state->message($invitation->inviterName),
            'tenant_id' => $invitation->tenantId,
            'tenant_name' => $invitation->tenantName,
            'account' => InvitationState::Open === $invitation->state ? $this->identity->me()->name() : null,
            'form' => InvitationState::Open === $invitation->state ? $form : null,
        ]), $status ?? $invitation->state->status());
    }

    /**
     * @param array<string, string> $parameters
     */
    private function redirect(string $route, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), Response::HTTP_SEE_OTHER);
    }
}
