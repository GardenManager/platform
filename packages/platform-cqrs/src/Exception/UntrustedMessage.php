<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Exception;

use RuntimeException;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

final class UntrustedMessage extends RuntimeException implements UnrecoverableExceptionInterface
{
    public static function received(string $messageClass): self
    {
        return new self(sprintf('%s came from a transport that did not verify its signature; set "sign" on that transport.', $messageClass));
    }
}
