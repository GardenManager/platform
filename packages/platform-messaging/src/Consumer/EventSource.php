<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Consumer;

/**
 * The records of the topics of a consumer group, as one member of the group receives them.
 */
interface EventSource
{
    /**
     * Joins the group.
     */
    public function open(): void;

    /**
     * The next record, or null when none arrived within $milliseconds; waiting keeps the membership of the group.
     */
    public function receive(int $milliseconds): ?Record;

    /**
     * Whether the partition of the record stayed with this member since it arrived.
     */
    public function owns(Record $record): bool;

    /**
     * Commits the offset after the record; false when the record is no longer this member's or the broker refused it.
     */
    public function commit(Record $record): bool;

    /**
     * Stops fetching from every partition of the member, also from those assigned meanwhile; a fetched record that the
     * member did not receive is fetched again on resume().
     */
    public function pause(): void;

    public function resume(): void;

    /**
     * The records after the committed offset of each partition of the member.
     *
     * @return list<array{topic: string, partition: int, records: int}>
     */
    public function lag(): array;

    /**
     * Leaves the group.
     */
    public function close(): void;
}
