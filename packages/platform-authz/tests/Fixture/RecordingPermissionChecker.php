<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Fixture;

use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;

/**
 * Answers every check alike and records it.
 */
final class RecordingPermissionChecker implements PermissionChecker
{
    /**
     * @var list<array{string, string, string, bool}>
     */
    public array $checks = [];

    public function __construct(
        private readonly bool $granted,
    ) {}

    public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
    {
        $this->checks[] = [(string) $principal, $permission, (string) $object, $accessChange];

        return $this->granted;
    }
}
