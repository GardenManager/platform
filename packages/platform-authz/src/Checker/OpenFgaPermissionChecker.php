<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Checker;

use Closure;
use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\Exception\OpenFgaRequestRefused;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\Exception\PermissionCheckFailed;
use GardenManager\Platform\Authz\Exception\PermissionCheckUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

/**
 * Asks OpenFGA whether `<principal>` holds the permission, a relation of the model, on `<type>:<id>`, with the
 * consistency of the ConsistencyPolicy, and remembers the answer for the rest of the request or message. A check that
 * OpenFGA does not answer denies: it logs an error and throws PermissionCheckUnavailable, or PermissionCheckFailed for
 * a check that OpenFGA refused.
 */
final readonly class OpenFgaPermissionChecker implements PermissionChecker
{
    /**
     * @param Closure(): OpenFgaClient $client the client, whose settings are read at the first check
     */
    public function __construct(
        private Closure $client,
        private CheckMemo $memo,
        private ConsistencyPolicy $policy,
        private CheckMetrics $metrics,
        private LoggerInterface $logger,
    ) {}

    public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
    {
        $check = new TupleKey((string) $principal, $permission, (string) $object);
        $remembered = $this->memo->answer($check, $accessChange);
        if (null !== $remembered) {
            $this->metrics->remembered($remembered);

            return $remembered;
        }
        $consistency = $this->policy->consistency($principal, $object, $accessChange);
        $started = hrtime(true);
        try {
            $allowed = $this->client()->check($check, $consistency);
        } catch (OpenFgaUnavailable $exception) {
            $this->metrics->called(CheckMetrics::UNAVAILABLE, $consistency, self::since($started));
            $this->failed('OpenFGA did not answer whether {principal} holds {permission} on {object}, which denies it.', $check, $consistency, $exception);

            throw new PermissionCheckUnavailable($check, $exception);
        } catch (OpenFgaRequestRefused $exception) {
            $this->metrics->called(CheckMetrics::REFUSED, $consistency, self::since($started));
            $this->failed('OpenFGA refused to check whether {principal} holds {permission} on {object}, which denies it.', $check, $consistency, $exception);

            throw new PermissionCheckFailed($check, $exception);
        }
        $this->metrics->called($allowed, $consistency, self::since($started));
        $this->memo->remember($check, $allowed, $consistency);
        $this->policy->answered($principal, $object);

        return $allowed;
    }

    /**
     * @throws OpenFgaUnavailable when the settings of the client are missing or invalid
     */
    private function client(): OpenFgaClient
    {
        try {
            return ($this->client)();
        } catch (InvalidArgumentException $exception) {
            throw OpenFgaUnavailable::notConfigured('Check', $exception);
        }
    }

    private function failed(string $message, TupleKey $check, Consistency $consistency, OpenFgaUnavailable|OpenFgaRequestRefused $exception): void
    {
        $this->logger->error($message, [
            'principal' => $check->user,
            'permission' => $check->relation,
            'object' => $check->object,
            'consistency' => $consistency->value,
            'exception' => $exception,
        ]);
    }

    private static function since(float|int $started): float
    {
        return (hrtime(true) - $started) / 1e9;
    }
}
