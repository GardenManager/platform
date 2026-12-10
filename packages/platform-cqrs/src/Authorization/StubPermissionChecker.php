<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Authorization;

use Psr\Log\LoggerInterface;

/**
 * Allows everything and logs each decision. The container refuses it in the prod environment.
 */
final readonly class StubPermissionChecker implements PermissionChecker
{
    public function __construct(
        private LoggerInterface $logger,
    ) {}

    public function isGranted(Principal $principal, string $permission, ObjectReference $object): bool
    {
        $this->logger->warning('The stub permission checker allowed {permission} on {object} for {principal}.', [
            'permission' => $permission,
            'object' => (string) $object,
            'principal' => (string) $principal,
        ]);

        return true;
    }
}
