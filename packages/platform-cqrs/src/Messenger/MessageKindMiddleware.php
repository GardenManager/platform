<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Messenger;

use GardenManager\Platform\Cqrs\Exception\UnexpectedMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * Lets only messages of one kind, Command or Query, through.
 */
final readonly class MessageKindMiddleware implements MiddlewareInterface
{
    /**
     * @param class-string $kind
     */
    public function __construct(
        private string $kind,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if (!$message instanceof $this->kind) {
            throw UnexpectedMessage::onBus($message::class, $this->kind);
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
