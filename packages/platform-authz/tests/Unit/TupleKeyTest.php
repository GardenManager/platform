<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Unit;

use GardenManager\Platform\Authz\TupleFilter;
use GardenManager\Platform\Authz\TupleKey;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(TupleKey::class)]
#[CoversClass(TupleFilter::class)]
final class TupleKeyTest extends TestCase
{
    public function testATupleIsItsUserRelationAndObject(): void
    {
        $tuple = new TupleKey('user:alice', 'member', 'tenant:t1');

        self::assertSame(['user' => 'user:alice', 'relation' => 'member', 'object' => 'tenant:t1'], $tuple->toArray());
        self::assertSame('tenant:t1#member@user:alice', $tuple->toString());
    }

    #[TestWith(['', 'member', 'tenant:t1'])]
    #[TestWith(['user:alice', ' ', 'tenant:t1'])]
    #[TestWith(['user:alice', 'member', ''])]
    public function testABlankPartIsRefused(string $user, string $relation, string $object): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TupleKey($user, $relation, $object);
    }

    public function testAFilterHasItsObjectAndOptionallyItsRelationAndUser(): void
    {
        self::assertSame(['object' => 'tenant:t1'], new TupleFilter('tenant:t1')->toArray());
        self::assertSame(['object' => 'tenant:', 'relation' => 'member', 'user' => 'user:alice'], new TupleFilter('tenant:', 'member', 'user:alice')->toArray());
        self::assertSame(['object' => 'tenant:', 'user' => 'user:alice'], new TupleFilter('tenant:', user: 'user:alice')->toArray());
    }

    public function testAFilterOfATypeNeedsAUser(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TupleFilter('tenant:', 'member');
    }

    public function testAFilterNeedsAnObject(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TupleFilter(' ');
    }
}
