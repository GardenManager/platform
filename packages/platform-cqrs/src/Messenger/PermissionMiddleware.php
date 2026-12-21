<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Messenger;

use GardenManager\Platform\Cqrs\Attribute\RequiresPermission;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Exception\UnexpectedMessage;
use GardenManager\Platform\Cqrs\Exception\UntrustedMessage;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\TrustStamp;

/**
 * Stops a message from a transport that did not verify its signature, a message without a permission declaration,
 * and one whose principal lacks the declared permission.
 */
final readonly class PermissionMiddleware implements MiddlewareInterface
{
    public function __construct(
        private PermissionChecker $checker,
        private PermissionDeclarations $declarations,
    ) {}

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if (!TrustStamp::isEnvelopeTrusted($envelope)) {
            throw UntrustedMessage::received($message::class);
        }
        $declaration = $this->declarations->of($message);
        if ($declaration instanceof RequiresPermission) {
            if (!$message instanceof Command && !$message instanceof Query) {
                throw UnexpectedMessage::onBus($message::class, Command::class . '|' . Query::class);
            }
            $object = $this->declarations->objectOf($message, $declaration);
            if (!$this->checker->isGranted($message->principal, $declaration->permission, $object, $declaration->accessChange)) {
                throw new PermissionDenied($message->principal, $declaration->permission, $object, $message::class);
            }
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
