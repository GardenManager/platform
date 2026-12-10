<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use LogicException;

final class UnexpectedMessage extends LogicException
{
    public static function onBus(string $messageClass, string $expected): self
    {
        return new self(sprintf('%s was dispatched on the bus of %s.', $messageClass, $expected));
    }
}
