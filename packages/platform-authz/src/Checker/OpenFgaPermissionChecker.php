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
 * consistency of the ConsistencyPolicy, and remembers the answer for the rest of the request or message; held() asks
 * which of several permissions it holds in one BatchCheck. A check that OpenFGA does not answer denies: it logs an
 * error and throws PermissionCheckUnavailable, or PermissionCheckFailed for a check that OpenFGA refused.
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

            throw new PermissionCheckUnavailable([$check], $exception);
        } catch (OpenFgaRequestRefused $exception) {
            $this->metrics->called(CheckMetrics::REFUSED, $consistency, self::since($started));
            $this->failed('OpenFGA refused to check whether {principal} holds {permission} on {object}, which denies it.', $check, $consistency, $exception);

            throw new PermissionCheckFailed([$check], $exception);
        }
        $this->metrics->called($allowed, $consistency, self::since($started));
        $this->memo->remember($check, $allowed, $consistency);
        $this->policy->answered($principal, $object);

        return $allowed;
    }

    /**
     * Which of the permissions the principal holds on the object, none of them guarding an access change: the memo
     * answers those it remembers, one BatchCheck with the consistency of the ConsistencyPolicy the rest, and the memo
     * keeps its answers. A BatchCheck that OpenFGA does not answer denies every permission it asked.
     *
     * @param list<string> $permissions relations of the type of the object
     *
     * @return list<string> the permissions held, in the order of $permissions
     *
     * @throws PermissionCheckUnavailable
     * @throws PermissionCheckFailed
     */
    public function held(Principal $principal, ObjectReference $object, array $permissions): array
    {
        $answers = [];
        $asked = [];
        foreach ($permissions as $permission) {
            $check = new TupleKey((string) $principal, $permission, (string) $object);
            $remembered = $this->memo->answer($check, false);
            if (null === $remembered) {
                $asked[$permission] = $check;
            } else {
                $this->metrics->remembered($remembered);
                $answers[$permission] = $remembered;
            }
        }
        if ([] !== $asked) {
            $checks = array_values($asked);
            $consistency = $this->policy->consistency($principal, $object, false);
            $started = hrtime(true);
            try {
                $allowed = $this->client()->batchCheck($checks, $consistency);
            } catch (OpenFgaUnavailable $exception) {
                $this->calledBatch(CheckMetrics::UNAVAILABLE, $checks, $consistency, self::since($started));
                $this->failedBatch('OpenFGA did not answer which of {permissions} {principal} holds on {object}, which denies them.', $checks, $consistency, $exception);

                throw new PermissionCheckUnavailable($checks, $exception);
            } catch (OpenFgaRequestRefused $exception) {
                $this->calledBatch(CheckMetrics::REFUSED, $checks, $consistency, self::since($started));
                $this->failedBatch('OpenFGA refused to check which of {permissions} {principal} holds on {object}, which denies them.', $checks, $consistency, $exception);

                throw new PermissionCheckFailed($checks, $exception);
            }
            $this->calledBatch($allowed, $checks, $consistency, self::since($started));
            foreach ($checks as $index => $check) {
                $answer = $allowed[$index] ?? false;
                $this->memo->remember($check, $answer, $consistency);
                $answers[$check->relation] = $answer;
            }
            $this->policy->answered($principal, $object);
        }

        return array_values(array_filter($permissions, static fn(string $permission): bool => $answers[$permission] ?? false));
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

    /**
     * Counts each check of a BatchCheck, with the duration of the BatchCheck.
     *
     * @param list<bool>|CheckMetrics::UNAVAILABLE|CheckMetrics::REFUSED $outcomes the answer to each check, or why OpenFGA gave none
     * @param list<TupleKey>                                             $checks
     */
    private function calledBatch(array|string $outcomes, array $checks, Consistency $consistency, float $seconds): void
    {
        foreach (is_array($outcomes) ? $outcomes : array_fill(0, count($checks), $outcomes) as $outcome) {
            $this->metrics->called($outcome, $consistency, $seconds);
        }
    }

    /**
     * @param non-empty-list<TupleKey> $checks
     */
    private function failedBatch(string $message, array $checks, Consistency $consistency, OpenFgaUnavailable|OpenFgaRequestRefused $exception): void
    {
        $this->logger->error($message, [
            'principal' => $checks[0]->user,
            'permissions' => implode(', ', array_map(static fn(TupleKey $check): string => $check->relation, $checks)),
            'object' => $checks[0]->object,
            'consistency' => $consistency->value,
            'exception' => $exception,
        ]);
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
