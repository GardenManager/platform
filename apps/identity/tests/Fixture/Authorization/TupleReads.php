<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Authorization;

use GardenManager\Platform\Authz\Consistency;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleKey;
use GardenManager\Platform\Authz\TupleStore;
use PHPUnit\Framework\Assert;
use Psr\Container\ContainerInterface;

/**
 * What the store of the test run holds, read through the client of a kernel.
 */
final class TupleReads
{
    /**
     * @phpstan-impure
     *
     * @return list<string> the tuples of the object, sorted, such as `tenant:<id>#owner@user:<id>`
     */
    public static function of(ContainerInterface $container, string $object): array
    {
        $store = $container->get(TupleStore::class);
        Assert::assertInstanceOf(TupleStore::class, $store);
        $tuples = array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $store->ofObject($object));
        sort($tuples);

        return $tuples;
    }

    /**
     * A Check that reads the datastore, which no cached answer of an earlier check of the run changes.
     */
    public static function holds(ContainerInterface $container, string $user, string $relation, string $object): bool
    {
        $client = $container->get(OpenFgaClient::class);
        Assert::assertInstanceOf(OpenFgaClient::class, $client);

        return $client->check(new TupleKey($user, $relation, $object), Consistency::HigherConsistency);
    }
}
