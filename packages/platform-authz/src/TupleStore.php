<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use Closure;
use GardenManager\Platform\Authz\Checker\RecentAuthorizationWrites;
use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Cqrs\Authorization\Principal;
use Generator;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

/**
 * The tuples of the store for code that keeps them in step with its own data. Reads go to the datastore. A write
 * deletes first and writes then, in chunks of OpenFgaClient::MAX_TUPLES_PER_WRITE tuples, each a transaction of its
 * own; afterwards every user or service that a tuple names checks with higher consistency for a while.
 */
final readonly class TupleStore
{
    /**
     * @param Closure(): OpenFgaClient $client the client, whose settings are read at its first call
     */
    public function __construct(
        private Closure $client,
        private RecentAuthorizationWrites $recentWrites,
    ) {}

    /**
     * @param string|null $relation only the tuples of this relation
     * @param string|null $user     only the tuples of this user or userset, such as `role:<tenant id>/<id>#assignee`
     *
     * @return list<TupleKey> the tuples of the object, such as `tenant:<id>`
     *
     * @throws OpenFgaException
     */
    public function ofObject(string $object, ?string $relation = null, ?string $user = null): array
    {
        $tuples = [];
        foreach ($this->pages(new TupleFilter($object, $relation, $user)) as $page) {
            array_push($tuples, ...$page);
        }

        return $tuples;
    }

    /**
     * Every tuple of the store, a page at a time.
     *
     * @return Generator<int, list<TupleKey>>
     *
     * @throws OpenFgaException
     */
    public function all(): Generator
    {
        yield from $this->pages(null);
    }

    /**
     * Deletes $deletes and then writes $writes; a write that fails leaves the chunks before it done.
     *
     * @param list<TupleKey> $writes
     * @param list<TupleKey> $deletes
     *
     * @throws OpenFgaException
     */
    public function write(array $writes, array $deletes = []): void
    {
        if ([] === $writes && [] === $deletes) {
            return;
        }
        $client = $this->client('Write');
        try {
            foreach (array_chunk($deletes, OpenFgaClient::MAX_TUPLES_PER_WRITE) as $chunk) {
                $client->write(deletes: $chunk);
            }
            foreach (array_chunk($writes, OpenFgaClient::MAX_TUPLES_PER_WRITE) as $chunk) {
                $client->write(writes: $chunk);
            }
        } finally {
            foreach (self::principals([...$deletes, ...$writes]) as $principal) {
                $this->recentWrites->record($principal);
            }
        }
    }

    /**
     * @return Generator<int, list<TupleKey>>
     *
     * @throws OpenFgaException
     */
    private function pages(?TupleFilter $filter): Generator
    {
        $client = $this->client('Read');
        $token = null;
        do {
            $page = $client->read($filter, OpenFgaClient::MAX_PAGE_SIZE, $token, Consistency::HigherConsistency);
            yield $page->tuples;
            $token = $page->continuationToken;
        } while (null !== $token);
    }

    /**
     * @throws OpenFgaUnavailable when the settings of the client are missing or invalid
     */
    private function client(string $operation): OpenFgaClient
    {
        try {
            return ($this->client)();
        } catch (InvalidArgumentException $exception) {
            throw OpenFgaUnavailable::notConfigured($operation, $exception);
        }
    }

    /**
     * The users and services the tuples name directly, each once; a userset such as `group:<id>#member` names none.
     *
     * @param list<TupleKey> $tuples
     *
     * @return list<Principal>
     */
    private static function principals(array $tuples): array
    {
        $principals = [];
        foreach ($tuples as $tuple) {
            [$type, $id] = explode(':', $tuple->user, 2) + ['', ''];
            $principal = match (true) {
                'user' === $type && Uuid::isValid($id) => Principal::user(Uuid::fromString($id)),
                'service' === $type && 1 === preg_match('/^[a-z][a-z0-9-]*$/', $id) => Principal::service($id),
                default => null,
            };
            if (null !== $principal) {
                $principals[(string) $principal] = $principal;
            }
        }

        return array_values($principals);
    }
}
