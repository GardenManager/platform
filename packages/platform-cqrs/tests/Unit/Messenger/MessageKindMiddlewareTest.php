<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Messenger;

use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\UnexpectedMessage;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Messenger\MessageKindMiddleware;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBus;

#[CoversClass(MessageKindMiddleware::class)]
final class MessageKindMiddlewareTest extends TestCase
{
    public function testRejectsAQueryOnTheCommandBus(): void
    {
        $bus = new MessageBus([new MessageKindMiddleware(Command::class)]);

        $this->expectException(UnexpectedMessage::class);
        $bus->dispatch(new CountProbesQuery(Principal::service('identity')));
    }
}
