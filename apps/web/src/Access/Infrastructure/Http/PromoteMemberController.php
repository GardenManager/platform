<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\DesignSystem\Application\Query\FormSubmission;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Makes the member an owner of the tenant of the URL and returns to the page of the member. Without the name of the
 * member the dialog shows again.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}/promote', name: 'access_member_promote', requirements: ['user' => Requirement::UUID], methods: ['POST'])]
final readonly class PromoteMemberController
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
        $userId = $member->member->person->userId;
        $form = $this->page->promotion($member);
        if ($this->submission->accepted($form, $request, fn() => $this->api->promote($this->tenant->get()->id, $userId))) {
            return $this->access->redirect($request, $this->pages->member($member), new TranslatableMessage('owner.promote.success', domain: 'access'));
        }

        return $this->page->again($request, $member, $form);
    }
}
