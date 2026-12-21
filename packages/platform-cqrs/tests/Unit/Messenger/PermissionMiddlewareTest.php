<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\Messenger;

use Closure;
use GardenManager\Platform\Cqrs\Authorization\ObjectReference;
use GardenManager\Platform\Cqrs\Authorization\PermissionChecker;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use GardenManager\Platform\Cqrs\Exception\InvalidPermissionDeclaration;
use GardenManager\Platform\Cqrs\Exception\MissingPermissionDeclaration;
use GardenManager\Platform\Cqrs\Exception\PermissionDenied;
use GardenManager\Platform\Cqrs\Exception\UntrustedMessage;
use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use GardenManager\Platform\Cqrs\Messenger\MessageKindMiddleware;
use GardenManager\Platform\Cqrs\Messenger\PermissionDeclarations;
use GardenManager\Platform\Cqrs\Messenger\PermissionMiddleware;
use GardenManager\Platform\Cqrs\Tests\Fixture\Invalid\DoublyDeclaredCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\Invalid\ObjectlessCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\Invalid\UndeclaredCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\CountProbesQuery;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\GrantProbeCommand;
use GardenManager\Platform\Cqrs\Tests\Fixture\Message\RecordProbeCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Throwable;

#[CoversClass(PermissionMiddleware::class)]
#[CoversClass(PermissionDeclarations::class)]
final class PermissionMiddlewareTest extends TestCase
{
    /** @var list<string> */
    private array $calls = [];

    private ?Throwable $stopped = null;

    public function testRejectsAMessageWithoutDeclarationBeforeTheHandler(): void
    {
        $this->assertStops(MissingPermissionDeclaration::class, new UndeclaredCommand($this->principal()), granted: true);

        self::assertSame([], $this->calls);
    }

    public function testRejectsAMessageWithBothDeclarations(): void
    {
        $this->assertStops(InvalidPermissionDeclaration::class, new DoublyDeclaredCommand($this->principal(), new Ulid()), granted: true);

        self::assertSame([], $this->calls);
    }

    public function testRejectsADeclaredObjectWithoutAnIdProperty(): void
    {
        $this->assertStops(InvalidPermissionDeclaration::class, new ObjectlessCommand($this->principal()), granted: true);

        self::assertSame([], $this->calls);
    }

    public function testADeniedCheckStopsTheChainBeforeValidationAndHandler(): void
    {
        $tenant = new Ulid();

        $this->assertStops(PermissionDenied::class, new RecordProbeCommand($this->principal(), $tenant, 'note'), granted: false);

        self::assertSame(['check can_record_probe on tenant:' . $tenant], $this->calls);
    }

    public function testAGrantedCheckRunsBeforeValidationAndHandler(): void
    {
        $tenant = new Ulid();

        $this->bus(Command::class, granted: true)->dispatch(new RecordProbeCommand($this->principal(), $tenant, 'note'));

        self::assertSame(['check can_record_probe on tenant:' . $tenant, 'validation', 'handler'], $this->calls);
    }

    public function testPassesTheAccessChangeMarkOfTheDeclarationToTheChecker(): void
    {
        $tenant = new Ulid();

        $this->bus(Command::class, granted: true)->dispatch(new GrantProbeCommand($this->principal(), $tenant));

        self::assertSame(['check can_grant_probe on tenant:' . $tenant . ' guarding an access change', 'validation', 'handler'], $this->calls);
    }

    public function testRefusesAMessageFromATransportThatDidNotVerifyIt(): void
    {
        $received = new Envelope(new RecordProbeCommand($this->principal(), new Ulid(), 'note'), [new ReceivedStamp('async')]);

        $this->assertStops(UntrustedMessage::class, $received, granted: true);

        self::assertSame([], $this->calls);
    }

    public function testHandlesAMessageFromATransportThatVerifiedIt(): void
    {
        $verified = new Envelope(
            new RecordProbeCommand($this->principal(), new Ulid(), 'note'),
            [new ReceivedStamp('async'), TrustStamp::trusted()],
        );

        $this->bus(Command::class, granted: true)->dispatch($verified);

        self::assertSame('handler', $this->calls[2] ?? null);
    }

    public function testAWorkerDoesNotRetryADeniedMessage(): void
    {
        $this->assertStops(PermissionDenied::class, new RecordProbeCommand($this->principal(), new Ulid(), 'note'), granted: false);

        self::assertInstanceOf(UnrecoverableExceptionInterface::class, $this->stopped);
    }

    public function testNoPermissionRequiredSkipsTheChecker(): void
    {
        $this->bus(Query::class, granted: false)->dispatch(new CountProbesQuery($this->principal()));

        self::assertSame(['validation', 'handler'], $this->calls);
    }

    /**
     * @param class-string<Throwable> $expected
     */
    private function assertStops(string $expected, Command|Envelope $message, bool $granted): void
    {
        try {
            $this->bus(Command::class, $granted)->dispatch($message);
        } catch (Throwable $exception) {
            self::assertInstanceOf($expected, $exception);
            $this->stopped = $exception;

            return;
        }
        self::fail(sprintf('The bus handled %s.', get_debug_type($message)));
    }

    /**
     * @param class-string $kind
     */
    private function bus(string $kind, bool $granted): MessageBus
    {
        $record = $this->record(...);
        $handler = static function () use ($record): void {
            $record('handler');
        };

        return new MessageBus([
            new MessageKindMiddleware($kind),
            new PermissionMiddleware($this->checker($granted), new PermissionDeclarations()),
            $this->validation(),
            new HandleMessageMiddleware(new HandlersLocator([
                UndeclaredCommand::class => [$handler],
                DoublyDeclaredCommand::class => [$handler],
                ObjectlessCommand::class => [$handler],
                RecordProbeCommand::class => [$handler],
                GrantProbeCommand::class => [$handler],
                CountProbesQuery::class => [$handler],
            ])),
        ]);
    }

    private function checker(bool $granted): PermissionChecker
    {
        return new readonly class ($granted, $this->record(...)) implements PermissionChecker {
            /**
             * @param Closure(string): void $record
             */
            public function __construct(
                private bool $granted,
                private Closure $record,
            ) {}

            public function isGranted(Principal $principal, string $permission, ObjectReference $object, bool $accessChange): bool
            {
                ($this->record)(sprintf('check %s on %s%s', $permission, $object, $accessChange ? ' guarding an access change' : ''));

                return $this->granted;
            }
        };
    }

    private function validation(): MiddlewareInterface
    {
        return new readonly class ($this->record(...)) implements MiddlewareInterface {
            /**
             * @param Closure(string): void $record
             */
            public function __construct(
                private Closure $record,
            ) {}

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                ($this->record)('validation');

                return $stack->next()->handle($envelope, $stack);
            }
        };
    }

    private function record(string $call): void
    {
        $this->calls[] = $call;
    }

    private function principal(): Principal
    {
        return Principal::user(Uuid::v4());
    }
}
