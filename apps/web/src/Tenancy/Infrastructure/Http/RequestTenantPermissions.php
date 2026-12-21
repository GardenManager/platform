<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\Tenancy\TenantContext;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Application\Query\TenantPermissions;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads the permissions of the user in the tenant of the page from identity at their first use in a request and keeps
 * them until kernel.reset. A failure of identity or of the call leaves the user without any of them, with a warning;
 * any other refusal, such as that of the membership gate, is left to the error handling, and the error page that
 * presents it finds the user without any of them, without a second call.
 */
final class RequestTenantPermissions implements TenantPermissions, ResetInterface
{
    private ?Ulid $tenant = null;

    /** @var list<string> */
    private array $permissions = [];

    public function __construct(
        private readonly TenancyApi $api,
        private readonly TenantContext $context,
        private readonly LoggerInterface $logger,
    ) {}

    public function holds(string $permission): bool
    {
        $tenant = $this->context->current();

        return null !== $tenant && in_array($permission, $this->of($tenant), true);
    }

    public function reset(): void
    {
        $this->tenant = null;
        $this->permissions = [];
    }

    /**
     * @return list<string>
     */
    #[HandlesApiFailures(reason: 'The permissions only hide what the user may not use, so a page shows nothing that needs one while identity cannot answer; the APIs still check.')]
    private function of(Ulid $tenant): array
    {
        if (null !== $this->tenant && $this->tenant->equals($tenant)) {
            return $this->permissions;
        }
        $this->tenant = $tenant;
        $this->permissions = [];
        try {
            $this->permissions = $this->api->myPermissions($tenant);
        } catch (ApiServerError|ApiTransportFailed $exception) {
            $this->logger->warning('The page shows nothing that needs a permission, since identity did not answer which permissions the user holds in tenant {tenant}: {message}', [
                'tenant' => (string) $tenant,
                'message' => $exception->getMessage(),
            ]);
        }

        return $this->permissions;
    }
}
