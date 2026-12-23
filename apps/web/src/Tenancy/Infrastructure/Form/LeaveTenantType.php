<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Form;

use Symfony\Component\Form\AbstractType;

/**
 * The confirmation of the dialog that ends the membership of the user: a button without fields.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class LeaveTenantType extends AbstractType
{
    public const string NAME = 'leave_tenant';
}
