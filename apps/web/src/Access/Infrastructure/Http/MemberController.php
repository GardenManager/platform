<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Web\Access\Infrastructure\Form\RemoveMemberType;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Twig\Environment;

/**
 * A member of the tenant of the URL with the roles and the permissions it holds and where each comes from, and the dialog
 * that removes it.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}', name: 'access_member', requirements: ['user' => Requirement::UUID], methods: ['GET'])]
final readonly class MemberController
{
    public function __construct(
        private Environment $twig,
        private FormFactoryInterface $forms,
        private CurrentTenant $tenant,
        private MemberPages $pages,
    ) {}

    public function __invoke(string $user): Response
    {
        $member = $this->pages->get($user);

        return new Response($this->twig->render('access/member.html.twig', [
            'tenant' => $this->tenant->get(),
            'member' => $member,
            'self' => $this->pages->isSignedIn($member->member->person->userId),
            'remove_form' => $this->forms->createNamed(RemoveMemberType::NAME, RemoveMemberType::class)->createView(),
            'breadcrumbs' => $this->pages->breadcrumbs($member),
        ]));
    }
}
