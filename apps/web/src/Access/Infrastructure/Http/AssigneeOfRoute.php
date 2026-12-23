<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * The member or the group in the URL of an assignment, and the pages that an action on it returns to.
 */
#[Exclude]
final readonly class AssigneeOfRoute
{
    /** The query of an action that starts at the page of the assignee and not at that of the role. */
    public const array ORIGIN = ['from' => 'assignee'];

    public function __construct(
        private ?string $user,
        private ?string $group,
    ) {}

    public static function isOrigin(Request $request): bool
    {
        return self::ORIGIN['from'] === ($request->query->all()['from'] ?? null);
    }

    public function id(): Uuid|Ulid
    {
        return null !== $this->user ? Uuid::fromString($this->user) : Ulid::fromString($this->group());
    }

    /**
     * The roles to assign to it.
     *
     * @return array{string, array<string, string>} the route and its parameters
     */
    public function candidatesOf(): array
    {
        return null !== $this->user ? ['access_member_role_candidates', ['user' => $this->user]] : ['access_group_role_candidates', ['group' => $this->group()]];
    }

    /**
     * The members or the groups to assign the role to.
     *
     * @return array{string, array<string, string>} the route and its parameters
     */
    public function candidatesFor(string $role): array
    {
        return [null !== $this->user ? 'access_role_member_candidates' : 'access_role_group_candidates', ['role' => $role]];
    }

    /**
     * @return array{string, array<string, string>, string} the route and its parameters, and the permission that shows it
     */
    public function page(): array
    {
        return null !== $this->user ? ['access_member', ['user' => $this->user], 'can_view_members'] : ['access_group', ['group' => $this->group()], 'can_manage_groups'];
    }

    private function group(): string
    {
        return $this->group ?? throw new LogicException('The route of an assignment names a member or a group.');
    }
}
