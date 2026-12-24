<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Answers is_granted('<permission>', new ObjectReference('<type>', $id)) for the user or service the
 * token names, through the PermissionChecker that the buses ask; any other token is denied.
 *
 * @extends Voter<string, ObjectReference>
 */
final class PermissionVoter extends Voter
{
    public function __construct(
        private readonly PermissionChecker $checker,
    ) {}

    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, ObjectReference::class, true);
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof ObjectReference && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $attribute);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $principal = Principal::ofUserIdentifier($token->getUserIdentifier());
        if (null === $principal) {
            $vote?->addReason('The token names no principal.');

            return false;
        }

        return $this->checker->isGranted($principal, $attribute, $subject, false);
    }
}
