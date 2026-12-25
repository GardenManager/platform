<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Presentation;

use GardenManager\Web\Access\Application\View\AssignedRole;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Application\View\PermissionSource;
use GardenManager\Web\Access\Application\View\TenantMember;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The texts of what identity names by a value of its API: the default roles, the permissions of the catalog, the roles of
 * a membership, the status of an invitation and the sources of a permission. A value that web does not know yet shows as it is.
 */
final class AccessTexts
{
    /**
     * The permissions that a role may hold, in the order of the catalog of identity.
     */
    public const array ROLE_PERMISSIONS = ['can_manage_members', 'can_manage_groups', 'can_manage_roles', 'can_view_audit_log'];

    public static function role(AssignedRole $role): TranslatableMessage
    {
        return match ($role->defaultRole) {
            'administrator' => new TranslatableMessage('role.name.administrator', domain: 'access'),
            'auditor' => new TranslatableMessage('role.name.auditor', domain: 'access'),
            default => self::verbatim($role->name ?? $role->defaultRole ?? (string) $role->id),
        };
    }

    public static function permission(string $permission): TranslatableMessage
    {
        return match ($permission) {
            'can_view_tenant' => new TranslatableMessage('permission.view_tenant.label', domain: 'common'),
            'can_view_members' => new TranslatableMessage('permission.view_members.label', domain: 'common'),
            'can_manage_tenant' => new TranslatableMessage('permission.manage_tenant.label', domain: 'common'),
            'can_delete_tenant' => new TranslatableMessage('permission.delete_tenant.label', domain: 'common'),
            'can_manage_members' => new TranslatableMessage('permission.manage_members.label', domain: 'common'),
            'can_manage_groups' => new TranslatableMessage('permission.manage_groups.label', domain: 'common'),
            'can_manage_roles' => new TranslatableMessage('permission.manage_roles.label', domain: 'common'),
            'can_view_audit_log' => new TranslatableMessage('permission.view_audit_log.label', domain: 'common'),
            default => self::verbatim($permission),
        };
    }

    /**
     * What a permission that a role may hold allows.
     */
    public static function description(string $permission): TranslatableMessage
    {
        return match ($permission) {
            'can_manage_members' => new TranslatableMessage('permission.manage_members.description', domain: 'common'),
            'can_manage_groups' => new TranslatableMessage('permission.manage_groups.description', domain: 'common'),
            'can_manage_roles' => new TranslatableMessage('permission.manage_roles.description', domain: 'common'),
            'can_view_audit_log' => new TranslatableMessage('permission.view_audit_log.description', domain: 'common'),
            default => self::verbatim($permission),
        };
    }

    public static function membership(TenantMember $member): TranslatableMessage
    {
        return match ($member->membership) {
            'owner' => new TranslatableMessage('membership.role.owner', domain: 'access'),
            'member' => new TranslatableMessage('membership.role.member', domain: 'access'),
            default => self::verbatim($member->membership),
        };
    }

    public static function invitationStatus(Invitation $invitation): TranslatableMessage
    {
        return match ($invitation->status) {
            'pending' => new TranslatableMessage('invitation.status.pending', domain: 'access'),
            'expired' => new TranslatableMessage('invitation.status.expired', domain: 'access'),
            'accepted' => new TranslatableMessage('invitation.status.accepted', domain: 'access'),
            'revoked' => new TranslatableMessage('invitation.status.revoked', domain: 'access'),
            default => self::verbatim($invitation->status),
        };
    }

    public static function source(PermissionSource $source): TranslatableMessage
    {
        $held = $source->role;

        return match (true) {
            'member' === $source->type => new TranslatableMessage('permission.source.member', domain: 'access'),
            'owner' === $source->type => new TranslatableMessage('permission.source.owner', domain: 'access'),
            'organization-admin' === $source->type => new TranslatableMessage('permission.source.organization_admin', domain: 'access'),
            null === $held => self::verbatim($source->type),
            null === $held->group => new TranslatableMessage('permission.source.role', ['role' => self::role($held->role)], 'access'),
            default => new TranslatableMessage('permission.source.group', ['role' => self::role($held->role), 'group' => $held->group->name], 'access'),
        };
    }

    /**
     * A text that nobody translates, such as a name that a tenant gave.
     */
    public static function verbatim(string $text): TranslatableMessage
    {
        return new TranslatableMessage('text.verbatim', ['text' => $text], 'access');
    }
}
