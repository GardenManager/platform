<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

final class PermissionDenied extends ProblemException implements UnrecoverableExceptionInterface
{
    public function __construct(
        public readonly Principal $principal,
        public readonly string $permission,
        public readonly ObjectReference $object,
        public readonly string $messageClass,
    ) {
        parent::__construct(
            sprintf('%s lacks %s on %s.', $principal, $permission, $object),
            ['principal' => (string) $principal, 'permission' => $permission, 'object' => (string) $object, 'message_class' => $messageClass],
        );
    }

    public function type(): string
    {
        return 'permission-denied';
    }

    public function title(): string
    {
        return 'Permission denied';
    }

    public function status(): int
    {
        return 403;
    }
}
