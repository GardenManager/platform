<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\AssignedGroup;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The members and groups that the role is assigned to, which the page gives with the tenant as parameters, in the order
 * they were assigned it. A row holds the URL that takes the role back.
 */
#[AsTaggedItem('access.role_assignees')]
final readonly class RoleAssigneesTable implements TableSource
{
    public function __construct(
        private RoleApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('role.assignees.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('member.name.label', domain: 'access')),
            new Column('email', new TranslatableMessage('member.email.label', domain: 'access')),
            new Column('kind', new TranslatableMessage('assignment.kind.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        [$tenant, $role] = [Parameters::ulid($parameters, 'tenant'), Parameters::ulid($parameters, 'role')];
        $assignees = $this->api->assignees($tenant, $role, $cursor);
        $row = fn(string $name, string $email, TranslatableMessage $kind, string $route, array $assignee): array => [
            'id' => implode('', $assignee),
            'name' => $name,
            'email' => $email,
            'kind' => $kind,
            'actionUrl' => $this->urls->generate($route, ['tenant' => (string) $tenant, 'role' => (string) $role, ...$assignee]),
        ];

        return new CursorPage(
            array_map(static fn(Member|AssignedGroup $assignee): array => $assignee instanceof Member
                ? $row($assignee->name(), $assignee->email ?? '', new TranslatableMessage('assignment.kind.member', domain: 'access'), 'access_role_member_unassign', ['user' => $assignee->userId->toRfc4122()])
                : $row($assignee->name, '', new TranslatableMessage('assignment.kind.group', domain: 'access'), 'access_role_group_unassign', ['group' => (string) $assignee->id]), $assignees->items),
            $assignees->next,
            $assignees->previous,
        );
    }
}
