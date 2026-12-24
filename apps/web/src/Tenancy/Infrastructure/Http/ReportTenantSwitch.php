<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Web\Tenancy\Application\Query\TenancyApi;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * Reports to identity, once the response is sent, that the user entered another tenant, which its audit log records. A
 * failure is a warning, and that switch has no entry.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class ReportTenantSwitch
{
    /** Before RenewUserAfterRefresh (0), since the call may refresh the tokens. */
    public const int PRIORITY = 16;
    private const string TENANT = '_entered_tenant';

    public function __construct(
        private TenancyApi $api,
        private RequestStack $requests,
        private LoggerInterface $logger,
    ) {}

    public static function afterResponse(Request $request, Ulid $tenantId): void
    {
        $request->attributes->set(self::TENANT, $tenantId);
    }

    /**
     * For a tenant that turned out not to admit the user, or that the request left.
     */
    public static function cancel(Request $request): void
    {
        $request->attributes->remove(self::TENANT);
    }

    #[HandlesApiFailures(reason: 'The response is sent and the page is open; the switch goes without its entry in the audit log.')]
    public function __invoke(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        $tenantId = $request->attributes->get(self::TENANT);
        if (!$tenantId instanceof Ulid) {
            return;
        }
        // The kernel took the request off the stack, where the access token source finds its session.
        $this->requests->push($request);
        try {
            $this->api->enterTenant($tenantId);
        } catch (Throwable $exception) {
            $this->logger->warning('identity did not record the switch of the tenant: {message}', ['message' => $exception->getMessage()]);
        } finally {
            $this->requests->pop();
        }
    }
}
