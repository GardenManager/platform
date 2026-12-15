<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Messenger;

use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Flushes the entity manager when the handler of a command returns, inside the scope of the command, so that its
 * changes are audited as the command's; the flush of doctrine_transaction after it finds nothing left. A command
 * that another handler dispatches flushes the changes that handler has not flushed yet too.
 */
final readonly class FlushInCommand implements MiddlewareInterface
{
    public function __construct(private ManagerRegistry $doctrine) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $envelope = $stack->next()->handle($envelope, $stack);
        $this->doctrine->getManager()->flush();

        return $envelope;
    }
}
