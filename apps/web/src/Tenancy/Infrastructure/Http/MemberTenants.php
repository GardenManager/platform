<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use GardenManager\Web\Tenancy\Application\View\MyTenant;
use Symfony\Component\Uid\Ulid;

/**
 * Finds a tenant among the tenants of the signed-in user, which identity lists page by page.
 */
final readonly class MemberTenants
{
    /** The pages read at most; a tenant after them counts as not found. */
    public const int MAX_PAGES = 20;

    public function __construct(
        private TenancyApi $api,
    ) {}

    /**
     * The tenant when it is one of the user's, of a membership or of an organization they administer, in any status;
     * else null.
     *
     * @throws ApiException
     */
    public function find(Ulid $tenantId): ?MyTenant
    {
        $page = $this->api->myTenants();
        for ($read = 1; ; ++$read) {
            foreach ($page->items as $tenant) {
                if ($tenant->id->equals($tenantId)) {
                    return $tenant;
                }
            }
            if (null === $page->next || $read >= self::MAX_PAGES) {
                return null;
            }
            $page = $this->api->myTenants($page->next);
        }
    }
}
