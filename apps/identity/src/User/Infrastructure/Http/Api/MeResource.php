<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Http\Api;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\Response;
use GardenManager\Identity\User\Application\Query\GetCurrentUserQuery;
use GardenManager\Identity\User\Application\View\UserView;
use GardenManager\Platform\Api\Audit\AuditClassification;
use GardenManager\Platform\Api\Audit\RouteAudit;
use GardenManager\Platform\Cqrs\Exception\NotAUser;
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
            extraProperties: ['problems' => GetCurrentUserQuery::PROBLEMS, 'audit' => new RouteAudit(AuditClassification::NotAudited, reason: 'The user is the caller, who reads their own record.')],
        ),
        new Post(
            uriTemplate: '/me/session',
            status: 200,
            description: 'Records the login of the caller and stores their record.',
            openapi: new Operation(
                summary: 'Start a session.',
                description: 'Records in the audit log of the cell that the caller signed in, and creates or updates their record from the claims of the access token. For a completed login only; PUT renews the record later.',
            ),
            input: false,
            processor: SessionProcessor::class,
            extraProperties: ['problems' => [NotAUser::class], 'audit' => AuditClassification::Write],
            name: 'start_session',
        ),
        new Put(
            uriTemplate: '/me/session',
            description: 'Stores the record of the caller again.',
            openapi: new Operation(
                summary: 'Renew a session.',
                description: 'Creates or updates the record of the caller from the claims of an access token that a refresh gave, and records no login.',
            ),
            input: false,
            read: false,
            processor: SessionProcessor::class,
            extraProperties: ['problems' => [NotAUser::class], 'audit' => AuditClassification::Write],
            name: 'renew_session',
        ),
        new Delete(
            uriTemplate: '/me/session',
            description: 'Records the logout of the caller.',
            openapi: new Operation(
                summary: 'End a session.',
                description: 'Records in the audit log of the cell that the caller signed out. The access token stays valid until it expires.',
                responses: [
                    204 => new Response('The logout is recorded.'),
                ],
            ),
            output: false,
            read: false,
            processor: EndSessionProcessor::class,
            extraProperties: ['problems' => [NotAUser::class], 'audit' => AuditClassification::Write],
            name: 'end_session',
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
