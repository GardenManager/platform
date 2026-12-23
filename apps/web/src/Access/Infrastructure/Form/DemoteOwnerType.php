<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;

/**
 * The confirmation of the dialog that makes an owner a member: a button without fields.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DemoteOwnerType extends AbstractType
{
    public const string NAME = 'demote_owner';
}
