<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Infrastructure\Form\DemoteOwnerType;
use GardenManager\Web\Access\Infrastructure\Form\PromoteMemberType;
use GardenManager\Web\Access\Infrastructure\Form\RemoveMemberType;
use GardenManager\Web\Access\Infrastructure\Form\TransferOwnershipType;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * The page of a member with the dialogs that change its membership, and the forms of those dialogs, which their
 * controllers submit. A form that shows again opens its dialog.
 */
final readonly class MemberPage
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private MemberApi $api,
        private CurrentTenant $tenant,
        private TenantPermissions $permissions,
        private MemberPages $pages,
        private AccessPages $access,
    ) {}

    /**
     * @param FormInterface<array<string, mixed>|null>|null $refused the form of the promotion or the transfer that shows again
     */
    public function render(MemberAccess $member, ?FormInterface $refused = null): Response
    {
        $isOwner = self::owns($member);
        $changesOwners = $this->permissions->holds('can_manage_tenant');
        $again = static fn(string $name): ?FormInterface => $refused?->getName() === $name ? $refused : null;

        return new Response($this->twig->render('access/member.html.twig', [
            'tenant' => $this->tenant->get(),
            'member' => $member,
            'self' => $this->pages->isSignedIn($member->member->person->userId),
            'signed_in_owns' => $changesOwners && !$isOwner && null !== $this->signedInOwner(),
            'remove_form' => $this->forms->createNamed(RemoveMemberType::NAME, RemoveMemberType::class)->createView(),
            'demote_form' => $changesOwners && $isOwner ? $this->demotion()->createView() : null,
            'promote_form' => $changesOwners && !$isOwner ? ($again(PromoteMemberType::NAME) ?? $this->promotion($member))->createView() : null,
            'transfer_form' => $changesOwners && !$isOwner ? ($again(TransferOwnershipType::NAME) ?? $this->transfer($member))->createView() : null,
            'open' => $refused?->getName(),
            'breadcrumbs' => $this->pages->breadcrumbs($member),
        ]), null === $refused ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * The answer to a form that was not accepted: the page with its dialog open, when the form has an error to show; after
     * a refusal of the API, which is a toast, a redirect to the page, or to the list once the user is no member any more.
     * When the page has the dialog no more, a toast says why.
     *
     * @param FormInterface<array<string, mixed>|null> $form
     */
    public function again(Request $request, MemberAccess $member, FormInterface $form): Response
    {
        $gone = match (true) {
            self::owns($member) => new TranslatableMessage('problem.already_owner', domain: 'access'),
            !$this->permissions->holds('can_manage_tenant') => new TranslatableMessage('problem.ownership_change', domain: 'access'),
            default => null,
        };
        $hasErrors = count($form->getErrors(true)) > 0;
        if ($hasErrors && null === $gone) {
            return $this->render($member, $form);
        }
        if ($hasErrors || !$form->isSubmitted()) {
            AccessPages::toast($request, 'error', $gone ?? new TranslatableMessage('action.refused', domain: 'access'));
        }

        return $this->access->redirect($request, $this->pages->whileMember($member->member->person->userId->toRfc4122(), $this->pages->member($member)));
    }

    /**
     * @return FormInterface<array<string, mixed>|null>
     */
    public function promotion(MemberAccess $member): FormInterface
    {
        return $this->forms->createNamed(PromoteMemberType::NAME, PromoteMemberType::class, options: ['member' => $member->member->person->name()]);
    }

    /**
     * @return FormInterface<array<string, mixed>|null>
     */
    public function demotion(): FormInterface
    {
        return $this->forms->createNamed(DemoteOwnerType::NAME, DemoteOwnerType::class);
    }

    /**
     * The signed-in owner is chosen, or the only owner.
     *
     * @return FormInterface<array<string, mixed>|null>
     */
    public function transfer(MemberAccess $member): FormInterface
    {
        $owners = $this->api->owners($this->tenant->get()->id);

        return $this->forms->createNamed(TransferOwnershipType::NAME, TransferOwnershipType::class, [
            TransferOwnershipType::OWNER => $this->signedInOwner() ?? (1 === count($owners) ? $owners[0] : null),
            TransferOwnershipType::KEY => Uuid::v4()->toRfc4122(),
        ], ['owners' => $owners, 'member' => $member->member->person->name()]);
    }

    private static function owns(MemberAccess $member): bool
    {
        return 'owner' === $member->member->membership;
    }

    private function signedInOwner(): ?Member
    {
        return array_find($this->api->owners($this->tenant->get()->id), fn(Member $owner): bool => $this->pages->isSignedIn($owner->userId));
    }
}
