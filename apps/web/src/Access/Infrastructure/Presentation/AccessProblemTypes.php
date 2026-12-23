<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Presentation;

use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\Presentation;
use GardenManager\Web\Error\Application\View\ProblemType;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The refusals of the members, the groups and the roles of identity. A member who left the tenant or the group meanwhile and a role that
 * was taken back meanwhile are a toast, as the page that the action returns to shows who is left.
 */
final readonly class AccessProblemTypes implements ProblemTypes
{
    public function problemTypes(): iterable
    {
        yield new ProblemType('group-not-found', new TranslatableMessage('problem.group_not_found', domain: 'access'));
        yield new ProblemType('group-name-taken', new TranslatableMessage('problem.group_name_taken', domain: 'access'), Presentation::FormErrors);
        yield new ProblemType('group-in-use', new TranslatableMessage('problem.group_in_use', domain: 'access'));
        yield new ProblemType('group-full', new TranslatableMessage('problem.group_full', domain: 'access'));
        yield new ProblemType('role-not-found', new TranslatableMessage('problem.role_not_found', domain: 'access'));
        yield new ProblemType('role-name-taken', new TranslatableMessage('problem.role_name_taken', domain: 'access'), Presentation::FormErrors);
        yield new ProblemType('role-locked', new TranslatableMessage('problem.role_locked', domain: 'access'));
        yield new ProblemType('role-in-use', new TranslatableMessage('problem.role_in_use', domain: 'access'));
        yield new ProblemType('role-full', new TranslatableMessage('problem.role_full', domain: 'access'));
        yield new ProblemType('role-assignment-not-found', new TranslatableMessage('problem.assignment_not_found', domain: 'access'), Presentation::Toast);
        yield new ProblemType('membership-not-found', new TranslatableMessage('problem.membership_not_found', domain: 'access'), Presentation::Toast);
        yield new ProblemType('tenant-last-owner', new TranslatableMessage('problem.last_owner', domain: 'access'), Presentation::Toast);
        yield new ProblemType('owner-removal-not-allowed', new TranslatableMessage('problem.owner_removal', domain: 'access'), Presentation::Toast);
        yield new ProblemType('ownership-change-not-allowed', new TranslatableMessage('problem.ownership_change', domain: 'access'), Presentation::Toast);
        yield new ProblemType('tenant-owner-not-found', new TranslatableMessage('problem.owner_not_found', domain: 'access'), Presentation::Toast);
        yield new ProblemType('already-owner', new TranslatableMessage('problem.already_owner', domain: 'access'), Presentation::Toast);
        yield new ProblemType('tenant-owners-full', new TranslatableMessage('problem.owners_full', domain: 'access'), Presentation::Toast);
        yield new ProblemType('group-member-not-found', new TranslatableMessage('problem.member_not_found', domain: 'access'), Presentation::Toast);
    }
}
