<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\Access\Infrastructure\Form\RoleType;
use GardenManager\Web\Access\Infrastructure\Form\TransferOwnershipType;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Makes the member an owner of the tenant of the URL in place of the chosen owner and returns to the page of the member,
 * or to a page that the user still may see. Without the name of the member the dialog shows again.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}/transfer-ownership', name: 'access_member_transfer', requirements: ['user' => Requirement::UUID], methods: ['POST'])]
final readonly class TransferOwnershipController
{
    public function __construct(
        private FormSubmission $submission,
        private MemberApi $api,
        private CurrentTenant $tenant,
        private MemberPages $pages,
        private MemberPage $page,
        private AccessPages $access,
    ) {}

    public function __invoke(Request $request, string $user): Response
    {
        $member = $this->pages->get($user);
        $form = $this->page->transfer($member);
        $transfer = function (mixed $data) use ($member): void {
            $owner = is_array($data) ? $data[TransferOwnershipType::OWNER] ?? null : null;
            $this->api->transfer($this->tenant->get()->id, $owner instanceof Member ? $owner->userId : null, $member->member->person->userId, RoleType::text($data, TransferOwnershipType::KEY));
        };
        if ($this->submission->accepted($form, $request, $transfer)) {
            return $this->access->redirect($request, $this->access->stillAllowed('can_view_members', $this->pages->member($member)), new TranslatableMessage('owner.transfer.success', domain: 'access'));
        }

        return $this->page->again($request, $member, $form);
    }
}
