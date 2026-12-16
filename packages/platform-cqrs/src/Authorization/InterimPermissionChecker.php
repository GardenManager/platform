<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use Psr\Log\LoggerInterface;

/**
 * The checker of an application until its real one exists: denies every permission, or allows each one and logs it
 * where the deployment turned on $allowAll, INTERIM_ALLOW_ALL_PERMISSIONS, as the thin chart of the first slice does.
 */
final readonly class InterimPermissionChecker implements PermissionChecker
{
    public const string SETTING = 'INTERIM_ALLOW_ALL_PERMISSIONS';

    public function __construct(
        private bool $allowAll,
        private LoggerInterface $logger,
    ) {}

    public function isGranted(Principal $principal, string $permission, ObjectReference $object): bool
    {
        if (!$this->allowAll) {
            return false;
        }
        $this->logger->warning('The interim permission checker allowed {permission} on {object} for {principal}.', [
            'permission' => $permission,
            'object' => (string) $object,
            'principal' => (string) $principal,
        ]);

        return true;
    }
}
