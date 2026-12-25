<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Twig;

use GardenManager\PHPStan\WorkerState;
use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiServerError;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Web\Tenancy\Infrastructure\Http\PendingTenants;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Uid\Ulid;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The state of a tenant that is being set up, which asks again every two seconds and enters the tenant once it is active.
 */
#[WorkerState(reason: 'Twig creates a separate, non-shared Live Component for each page.')]
#[AsLiveComponent('Tenancy:PendingTenant', template: 'tenancy/_pending.html.twig')]
final class PendingTenant
{
    use DefaultActionTrait;

    /** The id of the tenant, a ULID. */
    #[LiveProp]
    public string $id = '';

    #[LiveProp]
    public string $name = '';

    /** Whether it could not be set up. */
    #[LiveProp]
    public bool $failed = false;

    public function __construct(private readonly PendingTenants $pending) {}

    #[LiveAction]
    #[HandlesApiFailures(reason: 'The page looks again in two seconds; a message for each attempt would pile up.')]
    public function check(): ?RedirectResponse
    {
        try {
            $next = $this->pending->next(Ulid::fromString($this->id));
        } catch (ApiServerError|ApiTransportFailed) {
            return null;
        }
        if ($next instanceof RedirectResponse) {
            return $next;
        }
        $this->failed = $next->hasFailed();

        return null;
    }
}
