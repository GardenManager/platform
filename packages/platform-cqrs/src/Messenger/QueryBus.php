<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Messenger;

use GardenManager\Platform\Cqrs\Message\Query;
use LogicException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final readonly class QueryBus
{
    public function __construct(
        private MessageBusInterface $queryBus,
    ) {}

    /**
     * Returns the result of the one handler, and throws its own exception, not the HandlerFailedException.
     */
    public function ask(Query $query): mixed
    {
        try {
            $handled = $this->queryBus->dispatch($query)->all(HandledStamp::class);
        } catch (HandlerFailedException $exception) {
            throw $exception->getPrevious() ?? $exception;
        }
        if (1 !== count($handled)) {
            throw new LogicException(sprintf('%s was handled %d times instead of once.', $query::class, count($handled)));
        }

        return $handled[0]->getResult();
    }
}
