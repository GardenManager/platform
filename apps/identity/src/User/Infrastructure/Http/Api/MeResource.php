<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Identity\User\Domain\Exception\UserNotFound;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Tenancy\Attribute\TenantLess;

/**
 * The user the access token authenticates.
 */
#[TenantLess(reason: 'A user exists outside any tenant.')]
#[ApiResource(
    shortName: 'Me',
    operations: [
        new Get(
            uriTemplate: '/me',
            provider: MeProvider::class,
            extraProperties: ['problems' => [UserNotFound::class], 'audit' => new RouteAudit(AuditClassification::NotAudited, reason: 'The user is the caller, and the audit log holds the entries of a tenant only.')],
        ),
        new Post(
            uriTemplate: '/me/session',
            status: 200,
            input: false,
            processor: StartSessionProcessor::class,
            extraProperties: ['audit' => AuditClassification::Write],
            name: 'start_session',
        ),
    ],
    normalizationContext: ['skip_null_values' => false],
)]
final readonly class MeResource
{
    public function __construct(
        public string $principalId,
        public ?string $displayName,
        public ?string $email,
    ) {}

    public static function fromView(UserView $view): self
    {
        return new self($view->principalId->toRfc4122(), $view->displayName, $view->email);
    }
}
