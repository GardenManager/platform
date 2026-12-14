<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Message\Command;
use LogicException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Contracts\Service\ResetInterface;

final class CommandScope implements MiddlewareInterface, ResetInterface
{
    private ?Principal $actor = null;
    private int $level = 0;

    public function __construct(private readonly Connection $connection) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $command = $envelope->getMessage();
        if (!$command instanceof Command || !$this->connection->isTransactionActive()) {
            throw new LogicException('Expected a command in a tenant transaction.');
        }

        $previous = $this->actor;
        $level = $this->level;
        $this->actor = $command->principal;
        $this->level = $this->connection->getTransactionNestingLevel();
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $this->actor = $previous;
            $this->level = $level;
        }
    }

    public function actor(): Principal
    {
        if ($this->actor === null || $this->connection->getTransactionNestingLevel() < $this->level) {
            throw new LogicException('The outbox requires an active command transaction.');
        }

        return $this->actor;
    }

    public function reset(): void
    {
        $this->actor = null;
        $this->level = 0;
    }
}
