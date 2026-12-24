<?php

declare(strict_types=1);

namespace GardenManager\Identity\User\Infrastructure\Messaging;

use GardenManager\Identity\User\Application\AuthenticationAudit;
use GardenManager\Platform\Messaging\Outbox\OutboxEmitter;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Emits audit.cell-authentication.recorded.v1 through the outbox of identity, each event an aggregate of its own.
 */
final readonly class OutboxAuthenticationAudit implements AuthenticationAudit
{
    public const string TYPE = 'audit.cell-authentication.recorded.v1';
    private const int VERSION = 1;

    public function __construct(private OutboxEmitter $outbox) {}

    public function loggedIn(Uuid $userId): void
    {
        $this->emit('login', $userId);
    }

    public function loggedOut(Uuid $userId): void
    {
        $this->emit('logout', $userId);
    }

    private function emit(string $action, Uuid $userId): void
    {
        $this->outbox->emitWithoutTenant(self::TYPE, new Ulid(), self::VERSION, ['action' => $action, 'userId' => $userId->toRfc4122()]);
    }
}
