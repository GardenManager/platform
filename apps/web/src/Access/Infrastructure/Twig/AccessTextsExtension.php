<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Twig;

use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\PermissionSource;
use GardenManager\Web\Access\Application\View\TenantMember;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use Symfony\Component\Translation\TranslatableMessage;
use Twig\Attribute\AsTwigFilter;

/**
 * The texts of AccessTexts for the templates of the Access module, each a translatable that the template translates.
 */
final readonly class AccessTextsExtension
{
    #[AsTwigFilter('role_name')]
    public function role(AssignedRole $role): TranslatableMessage
    {
        return AccessTexts::role($role);
    }

    #[AsTwigFilter('permission_name')]
    public function permission(string $permission): TranslatableMessage
    {
        return AccessTexts::permission($permission);
    }

    #[AsTwigFilter('membership_name')]
    public function membership(TenantMember $member): TranslatableMessage
    {
        return AccessTexts::membership($member);
    }

    #[AsTwigFilter('permission_source')]
    public function source(PermissionSource $source): TranslatableMessage
    {
        return AccessTexts::source($source);
    }
}
