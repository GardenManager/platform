<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;

/**
 * The button that assigns a role or takes it back: a form without fields, whose template writes the CSRF token.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class RoleAssignmentType extends AbstractType
{
    public const string NAME = 'role_assignment';
}
