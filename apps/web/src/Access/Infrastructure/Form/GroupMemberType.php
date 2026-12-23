<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;

/**
 * The button of a row that adds or removes a member: a form without fields, whose template writes the CSRF token.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class GroupMemberType extends AbstractType
{
    public const string NAME = 'group_member';
}
