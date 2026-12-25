<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Domain\Enum;

use GardenManager\Identity\Tenancy\Domain\Enum\TenantStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantStatus::class)]
final class TenantStatusTest extends TestCase
{
    private const array ALLOWED = [
        'provisioning' => ['failed', 'active', 'deleting'],
        'failed' => ['provisioning', 'deleting'],
        'active' => ['suspended', 'deleting'],
        'suspended' => ['active', 'deleting'],
        'deleting' => [],
    ];

    /**
     * @return iterable<string, array{TenantStatus, TenantStatus}>
     */
    public static function allowedTransitions(): iterable
    {
        foreach (self::pairs() as $name => [$from, $to]) {
            if (in_array($to->value, self::ALLOWED[$from->value], true)) {
                yield $name => [$from, $to];
            }
        }
    }

    /**
     * @return iterable<string, array{TenantStatus, TenantStatus}>
     */
    public static function forbiddenTransitions(): iterable
    {
        foreach (self::pairs() as $name => [$from, $to]) {
            if (!in_array($to->value, self::ALLOWED[$from->value], true)) {
                yield $name => [$from, $to];
            }
        }
    }

    #[DataProvider('allowedTransitions')]
    public function testAnAllowedTransition(TenantStatus $from, TenantStatus $to): void
    {
        self::assertTrue($from->canTransitionTo($to));
    }

    #[DataProvider('forbiddenTransitions')]
    public function testAForbiddenTransition(TenantStatus $from, TenantStatus $to): void
    {
        self::assertFalse($from->canTransitionTo($to));
    }

    public function testThePairsCoverEveryTransition(): void
    {
        self::assertCount(9, iterator_to_array(self::allowedTransitions()));
        self::assertCount(16, iterator_to_array(self::forbiddenTransitions()));
    }

    /**
     * @return iterable<string, array{TenantStatus, TenantStatus}>
     */
    private static function pairs(): iterable
    {
        foreach (TenantStatus::cases() as $from) {
            foreach (TenantStatus::cases() as $to) {
                yield $from->value . ' to ' . $to->value => [$from, $to];
            }
        }
    }
}
