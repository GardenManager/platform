<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Uid\Uuid;

/**
 * Answers is_granted('<permission>', new ObjectReference('<type>', $id)) for the user the token names, whose user
 * identifier is the principal id, through the PermissionChecker that the buses ask; any other token is denied.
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
        $identifier = $token->getUserIdentifier();
        if (!Uuid::isValid($identifier, Uuid::FORMAT_RFC_4122)) {
            $vote?->addReason('The token names no principal id.');

            return false;
        }

        return $this->checker->isGranted(Principal::user(Uuid::fromString($identifier)), $attribute, $subject, false);
    }
}
