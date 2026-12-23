<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Application\View\TenantMember;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The members of the tenant that the page gives as the parameter tenant, in the order they joined it, or those that its
 * parameter search finds. A row holds the link to its member.
 */
#[AsTaggedItem('access.members')]
final readonly class MembersTable implements TableSource
{
    public function __construct(
        private MemberApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('tenant_member.list.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('name', new TranslatableMessage('member.name.label', domain: 'access')),
            new Column('email', new TranslatableMessage('member.email.label', domain: 'access')),
            new Column('membership', new TranslatableMessage('membership.role.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('name');
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $tenant = Parameters::ulid($parameters, 'tenant');
        $members = $this->api->members($tenant, $cursor, $parameters['search'] ?? null);

        return new CursorPage(
            array_map(fn(TenantMember $member): array => [
                'name' => $member->person->name(),
                'email' => $member->person->email ?? '',
                'membership' => AccessTexts::membership($member),
                'url' => $this->urls->generate('access_member', ['tenant' => (string) $tenant, 'user' => $member->person->userId->toRfc4122()]),
            ], $members->items),
            $members->next,
            $members->previous,
        );
    }
}
