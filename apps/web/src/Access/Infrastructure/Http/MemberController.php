<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A member of the tenant of the URL with the roles and the permissions it holds and where each comes from, and the dialogs
 * that remove it and change who owns the tenant.
 */
#[AsController]
#[Route('/t/{tenant}/members/{user}', name: 'access_member', requirements: ['user' => Requirement::UUID], methods: ['GET'])]
final readonly class MemberController
{
    public function __construct(
        private MemberPages $pages,
        private MemberPage $page,
    ) {}

    public function __invoke(string $user): Response
    {
        return $this->page->render($this->pages->get($user));
    }
}
