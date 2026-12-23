<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Table;

use DateTimeImmutable;
use DateTimeZone;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Web\Access\Application\Query\TenantInvitationApi;
use GardenManager\Web\Access\Application\View\Invitation;
use GardenManager\Web\Access\Infrastructure\Presentation\AccessTexts;
use GardenManager\Web\DesignSystem\Application\Query\TableSource;
use GardenManager\Web\DesignSystem\Application\View\Column;
use GardenManager\Web\DesignSystem\Application\View\Sort;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The open or the closed invitations of the tenant that the page gives as the parameters state and tenant, the newest
 * first. A row of an open one holds the URLs that send it again and revoke it, which return to its page of the list,
 * each with an idempotency key of its own.
 */
#[AsTaggedItem('access.invitations')]
final readonly class InvitationsTable implements TableSource
{
    public function __construct(
        private TenantInvitationApi $api,
        private UrlGeneratorInterface $urls,
    ) {}

    public function caption(): TranslatableInterface
    {
        return new TranslatableMessage('invitation.list.caption', domain: 'access');
    }

    public function columns(): array
    {
        return [
            new Column('email', new TranslatableMessage('invitation.email.label', domain: 'access')),
            new Column('status', new TranslatableMessage('invitation.status.label', domain: 'access')),
            new Column('inviter', new TranslatableMessage('invitation.inviter.label', domain: 'access')),
            new Column('createdAt', new TranslatableMessage('invitation.created_at.label', domain: 'access')),
            new Column('expiresAt', new TranslatableMessage('invitation.expires_at.label', domain: 'access')),
        ];
    }

    public function defaultSort(): Sort
    {
        return new Sort('createdAt', descending: true);
    }

    public function page(Sort $sort, ?string $cursor, array $parameters): CursorPage
    {
        $tenant = Parameters::ulid($parameters, 'tenant');
        $state = Invitation::CLOSED === ($parameters['state'] ?? null) ? Invitation::CLOSED : Invitation::OPEN;
        $invitations = $this->api->invitations($tenant, $state, $cursor);

        return new CursorPage(
            array_map(fn(Invitation $invitation): array => [
                'id' => (string) $invitation->id,
                'email' => $invitation->email,
                'status' => $invitation->status,
                'statusLabel' => AccessTexts::invitationStatus($invitation),
                'inviter' => $invitation->inviter->name(),
                'createdAt' => self::time($invitation->createdAt),
                'expiresAt' => $invitation->isOpen() ? self::time($invitation->expiresAt) : null,
                'open' => $invitation->isOpen(),
                'resendUrl' => $this->url('access_invitation_resend', $tenant, $invitation, $cursor),
                'resendKey' => Uuid::v4()->toRfc4122(),
                'revokeUrl' => $this->url('access_invitation_revoke', $tenant, $invitation, $cursor),
                'revokeKey' => Uuid::v4()->toRfc4122(),
            ], $invitations->items),
            $invitations->next,
            $invitations->previous,
        );
    }

    private function url(string $route, Ulid $tenant, Invitation $invitation, ?string $cursor): string
    {
        return $this->urls->generate($route, [
            'tenant' => (string) $tenant,
            'invitation' => (string) $invitation->id,
            ...(null === $cursor ? [] : ['cursor' => $cursor]),
        ]);
    }

    /**
     * @return array{iso: string, text: string}
     */
    private static function time(DateTimeImmutable $time): array
    {
        $utc = $time->setTimezone(new DateTimeZone('UTC'));

        return ['iso' => $utc->format('Y-m-d\TH:i:s\Z'), 'text' => $utc->format('Y-m-d H:i')];
    }
}
