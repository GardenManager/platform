<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;

/**
 * The confirmation of the dialog that removes a member from the tenant: a button without fields.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class RemoveMemberType extends AbstractType
{
    public const string NAME = 'remove_member';
}
