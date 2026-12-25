<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Unit\Consumer;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use GardenManager\Platform\Messaging\Consumer\TransientFailure;
use GardenManager\Platform\Messaging\Consumer\TransientFailures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

#[CoversClass(TransientFailures::class)]
final class TransientFailuresTest extends TestCase
{
    /**
     * @return iterable<string, array{Throwable, bool}>
     */
    public static function failures(): iterable
    {
        $driver = new class ('The driver failed.') extends AbstractException {};
        $marked = new class ('The store is away.') extends RuntimeException implements TransientFailure {};

        yield 'a lost connection' => [new ConnectionException($driver, null), true];
        yield 'a deadlock' => [new DeadlockException($driver, null), true];
        yield 'a marked failure' => [$marked, true];
        yield 'a failure caused by a marked one' => [new RuntimeException('The handler failed.', previous: $marked), true];
        yield 'a violated constraint' => [new UniqueConstraintViolationException($driver, null), false];
        yield 'any other failure' => [new RuntimeException('The handler failed.'), false];
    }

    #[DataProvider('failures')]
    public function testOnlyAFailureThatSaysNothingAboutTheWorkIsTransient(Throwable $failure, bool $transient): void
    {
        self::assertSame($transient, TransientFailures::include($failure));
    }
}
