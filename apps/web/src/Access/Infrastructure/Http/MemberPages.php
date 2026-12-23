<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Web\Access\Application\Query\MemberApi;
use GardenManager\Web\Access\Application\View\MemberAccess;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\Shell\Application\View\Breadcrumb;
use GardenManager\Web\Tenancy\Application\Query\CurrentTenant;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Uuid;

/**
 * The pages of the members: the member that a page is about, their URLs and their breadcrumbs.
 */
final readonly class MemberPages
{
    public function __construct(
        private MemberApi $api,
        private CurrentTenant $tenant,
        private AccessPages $pages,
        private Security $security,
    ) {}

    /**
     * @throws NotFoundHttpException when the user is no member of the tenant
     */
    public function get(string $user): MemberAccess
    {
        return $this->find($user) ?? throw new NotFoundHttpException('The user is no member of the tenant.');
    }

    /**
     * The URL of a page about the member, after an action that was refused: the list once the user is no member any more.
     */
    public function whileMember(string $user, string $url): string
    {
        return null === $this->find($user) ? $this->list() : $url;
    }

    #[HandlesApiFailures(reason: 'A user who is no member is a toast after an action, and for a page about the member the page that does not exist.')]
    private function find(string $user): ?MemberAccess
    {
        try {
            return $this->api->member($this->tenant->get()->id, Uuid::fromString($user));
        } catch (ApiNotFound) {
            return null;
        }
    }

    public function isSignedIn(Uuid $user): bool
    {
        return $this->security->getUser()?->getUserIdentifier() === $user->toRfc4122();
    }

    public function list(): string
    {
        return $this->pages->url('access_members');
    }

    public function member(MemberAccess $member): string
    {
        return $this->url('access_member', $member);
    }

    public function url(string $route, MemberAccess $member): string
    {
        return $this->pages->url($route, ['user' => $member->member->person->userId->toRfc4122()]);
    }

    /**
     * @return non-empty-list<Breadcrumb>
     */
    public function breadcrumbs(?MemberAccess $member = null, ?TranslatableMessage $page = null): array
    {
        return $this->pages->breadcrumbs(
            new Breadcrumb(new TranslatableMessage('tenant_member.list.title', domain: 'access'), $this->list()),
            null === $member ? null : new Breadcrumb(AccessTexts::verbatim($member->member->person->name()), $this->member($member)),
            $page,
        );
    }
}
