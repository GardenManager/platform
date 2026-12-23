<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Presentation;

use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\Presentation;
use GardenManager\Web\Error\Application\View\ProblemType;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The refusals of the groups of identity. A member who left the tenant or the group meanwhile is a toast, as the page
 * that the action returns to shows who is left.
 */
final readonly class AccessProblemTypes implements ProblemTypes
{
    public function problemTypes(): iterable
    {
        yield new ProblemType('group-not-found', new TranslatableMessage('problem.group_not_found', domain: 'access'));
        yield new ProblemType('group-name-taken', new TranslatableMessage('problem.group_name_taken', domain: 'access'), Presentation::FormErrors);
        yield new ProblemType('group-in-use', new TranslatableMessage('problem.group_in_use', domain: 'access'));
        yield new ProblemType('group-full', new TranslatableMessage('problem.group_full', domain: 'access'));
        yield new ProblemType('membership-not-found', new TranslatableMessage('problem.membership_not_found', domain: 'access'), Presentation::Toast);
        yield new ProblemType('group-member-not-found', new TranslatableMessage('problem.member_not_found', domain: 'access'), Presentation::Toast);
    }
}
