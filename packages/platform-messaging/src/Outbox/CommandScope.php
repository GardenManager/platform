<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Persistence\Dbal\TenantConnection;
use LogicException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CommandScope implements MiddlewareInterface, ResetInterface
{
    /** @var array{actor: Principal, level: int, marker: object}|null */
    private ?array $current = null;

    public function __construct(private readonly TenantConnection $connection) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $command = $envelope->getMessage();
        $level = $this->connection->getTransactionNestingLevel();
        $marker = $this->connection->transactionMarker($level);
        if (!$command instanceof Command || $marker === null) {
            throw new LogicException('Expected a command in a tenant transaction.');
        }

        $previous = $this->current;
        $this->current = ['actor' => $command->principal, 'level' => $level, 'marker' => $marker];
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $this->current = $previous;
        }
    }

    public function actor(): Principal
    {
        if ($this->current === null || $this->connection->transactionMarker($this->current['level']) !== $this->current['marker']) {
            throw new LogicException('The outbox requires an active command transaction.');
        }

        return $this->current['actor'];
    }

    public function reset(): void
    {
        $this->current = null;
    }
}
