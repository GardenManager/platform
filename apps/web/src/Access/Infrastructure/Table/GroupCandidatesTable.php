<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\GroupApi;
use GardenManager\Web\Access\Application\View\Member;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The members of the tenant who are not in the group, both of which the page gives as parameters, in the order they
 * joined the tenant. A row holds the URL that puts its member into the group and returns to this page of the list.
 */
#[AsTaggedItem('access.group_candidates')]
final readonly class GroupCandidatesTable implements TableSource
{
    public function __construct(
        private GroupApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('member.candidates.caption', domain: 'access');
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
        $tenant = Parameters::ulid($parameters, 'tenant');
        $group = Parameters::ulid($parameters, 'group');
        $members = $this->api->candidates($tenant, $group, $cursor);

        return new CursorPage(
            array_map(fn(Member $member): array => [
                'userId' => $member->userId->toRfc4122(),
                'name' => $member->name(),
                'email' => $member->email ?? '',
                'actionUrl' => $this->urls->generate('access_group_member_add', [
                    'tenant' => (string) $tenant,
                    'group' => (string) $group,
                    'user' => $member->userId->toRfc4122(),
                    ...(null === $cursor ? [] : ['cursor' => $cursor]),
                ]),
            ], $members->items),
            $members->next,
            $members->previous,
        );
    }
}
