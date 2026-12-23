<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Web\Access\Application\Query\TenantInvitationApi;
use GardenManager\Web\Access\Infrastructure\Form\GroupType;
use GardenManager\Web\Access\Infrastructure\Form\InvitationActionType;
use GardenManager\Web\Access\Infrastructure\Form\InvitationType;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessProblemTypes;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Invites an address to the tenant of the URL and shows the invitations. When an invitation for the address is open, the
 * form offers to send that one again. The form shows only to a user who may manage the members, as no call of the API
 * refuses it before it is sent.
 */
#[AsController]
#[Route('/t/{tenant}/invitations/new', name: 'access_invitation_create', methods: ['GET', 'POST'])]
final readonly class CreateInvitationController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private FormSubmission $submission,
        private TenantInvitationApi $api,
        private CurrentTenant $tenant,
        private InvitationPages $pages,
        private AccessPages $access,
        private TenantPermissions $permissions,
    ) {}

    public function __invoke(Request $request): Response
    {
        $tenant = $this->tenant->get();
        $form = $this->forms->createNamed('invitation', InvitationType::class, [InvitationType::KEY => Uuid::v4()->toRfc4122()]);
        $invite = function (mixed $data) use ($tenant): void {
            $this->api->invite($tenant->id, GroupType::text($data, InvitationType::EMAIL), GroupType::text($data, InvitationType::KEY));
        };
        if ($this->submission->accepted($form, $request, $invite)) {
            return $this->access->redirect($request, $this->pages->list(), new TranslatableMessage('invitation.create.success', domain: 'access'));
        }
        if (!$form->isSubmitted() && !$this->permissions->holds('can_manage_members')) {
            throw new AccessDeniedHttpException('The user may not manage the members of the tenant.');
        }
        $open = self::openInvitation($form);

        return new Response($this->twig->render('access/invitation_create.html.twig', [
            'tenant' => $tenant,
            'form' => $form->createView(),
            'open_invitation' => $open,
            'resend_form' => null === $open ? null : $this->forms->createNamed(InvitationActionType::NAME, InvitationActionType::class, [InvitationActionType::KEY => Uuid::v4()->toRfc4122()])->createView(),
            'list_url' => $this->pages->list(),
            'breadcrumbs' => $this->pages->breadcrumbs(new TranslatableMessage('invitation.create.title', domain: 'access')),
        ]), $this->submission->status($form));
    }

    /**
     * The open invitation for the address that identity named when it refused the form.
     *
     * @template T
     *
     * @param FormInterface<T> $form
     */
    private static function openInvitation(FormInterface $form): ?Ulid
    {
        foreach ($form->getErrors() as $error) {
            $refusal = $error->getCause();
            if ($refusal instanceof ApiProblemException && AccessProblemTypes::INVITATION_ALREADY_OPEN === $refusal->type()) {
                return AccessAnswers::id($refusal->problem->extensions['invitationId'] ?? null);
            }
        }

        return null;
    }
}
