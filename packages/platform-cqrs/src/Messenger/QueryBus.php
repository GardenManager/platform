<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Messenger;

use GardenManager\Platform\Cqrs\Message\Query;
use LogicException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final readonly class QueryBus
{
    public function __construct(
        private MessageBusInterface $queryBus,
    ) {}

    /**
     * @template TResult
     *
     * @param Query<TResult> $query
     *
     * @return TResult
     */
    public function ask(Query $query): mixed
    {
        $handled = $this->queryBus->dispatch($query)->all(HandledStamp::class);
        if (1 !== count($handled)) {
            throw new LogicException(sprintf('%s was handled %d times instead of once.', $query::class, count($handled)));
        }

        /** @var TResult */
        return $handled[0]->getResult();
    }
}
