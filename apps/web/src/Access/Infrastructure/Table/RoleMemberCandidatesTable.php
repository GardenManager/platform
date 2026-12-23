<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\RoleApi;
use GardenManager\Web\Access\Application\View\TenantMember;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The members of the tenant that the role is not assigned to themselves, both of which the page gives as parameters. A row
 * holds the URL that assigns the role and returns to this page of the list.
 */
#[AsTaggedItem('access.role_member_candidates')]
final readonly class RoleMemberCandidatesTable implements TableSource
{
    public function __construct(
        private RoleApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('assignment.member.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('member.name.label', domain: 'access')),
            new Column('email', new TranslatableMessage('member.email.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        [$tenant, $role] = [Parameters::ulid($parameters, 'tenant'), Parameters::ulid($parameters, 'role')];
        $members = $this->api->memberCandidates($tenant, $role, $cursor);

        return new CursorPage(
            array_map(fn(TenantMember $member): array => [
                'id' => $member->person->userId->toRfc4122(),
                'name' => $member->person->name(),
                'email' => $member->person->email ?? '',
                'actionUrl' => $this->urls->generate('access_role_member_assign', ['tenant' => (string) $tenant, 'role' => (string) $role, 'user' => $member->person->userId->toRfc4122(), ...(null === $cursor ? [] : ['cursor' => $cursor])]),
            ], $members->items),
            $members->next,
            $members->previous,
        );
    }
}
