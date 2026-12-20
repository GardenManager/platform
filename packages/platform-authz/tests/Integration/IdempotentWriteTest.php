<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\Exception\OpenFgaRequestRefused;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\TupleKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A Write ignores a tuple that exists and a delete of one that does not; a Write that OpenFGA refuses writes nothing.
 */
#[CoversClass(OpenFgaClient::class)]
final class IdempotentWriteTest extends TestCase
{
    private OpenFgaSettings $settings;
    private OpenFgaClient $client;

    protected function setUp(): void
    {
        $this->settings = TestOpenFga::stores()->create('platform-authz-write', TestOpenFga::model());
        $this->client = TestOpenFga::client($this->settings);
    }

    protected function tearDown(): void
    {
        TestOpenFga::stores()->delete($this->settings);
    }

    public function testWritingATupleTwiceSucceedsAndStoresItOnce(): void
    {
        $tuple = new TupleKey('user:alice', 'member', 'tenant:t1');

        $this->client->write([$tuple]);
        $this->client->write([$tuple]);

        self::assertSame(['tenant:t1#member@user:alice'], $this->stored());
    }

    public function testDeletingAMissingTupleSucceeds(): void
    {
        $tuple = new TupleKey('user:alice', 'member', 'tenant:t1');
        $this->client->write([$tuple]);

        $this->client->write(deletes: [$tuple]);
        $this->client->write(deletes: [$tuple]);
        $this->client->write(deletes: [new TupleKey('user:bob', 'member', 'tenant:t1')]);

        self::assertSame([], $this->stored());
    }

    public function testAWriteOfExistingAndNewTuplesAndOfPresentAndMissingDeletesSucceeds(): void
    {
        $this->client->write([new TupleKey('user:alice', 'member', 'tenant:t1'), new TupleKey('user:bob', 'member', 'tenant:t1')]);

        $this->client->write(
            [new TupleKey('user:alice', 'member', 'tenant:t1'), new TupleKey('user:carol', 'member', 'tenant:t1')],
            [new TupleKey('user:bob', 'member', 'tenant:t1'), new TupleKey('user:dave', 'member', 'tenant:t1')],
        );

        self::assertSame(['tenant:t1#member@user:alice', 'tenant:t1#member@user:carol'], $this->stored());
    }

    public function testAWriteWithOneTupleTheModelRefusesWritesNothing(): void
    {
        try {
            $this->client->write([new TupleKey('user:alice', 'member', 'tenant:t1'), new TupleKey('user:alice', 'owner', 'tenant:t1')]);
            self::fail('A tuple of a relation the model does not define was written.');
        } catch (OpenFgaRequestRefused $refused) {
            self::assertSame(400, $refused->status);
            self::assertSame('validation_error', $refused->errorCode);
            self::assertStringContainsString('tenant:t1#owner@user:alice', $refused->getMessage());
        }

        self::assertSame([], $this->stored());
    }

    public function testATupleInTheWritesAndTheDeletesOfOneWriteIsRefused(): void
    {
        $tuple = new TupleKey('user:alice', 'member', 'tenant:t1');

        try {
            $this->client->write([$tuple], [$tuple]);
            self::fail('A tuple was written and deleted in one Write.');
        } catch (OpenFgaRequestRefused $refused) {
            self::assertSame(400, $refused->status);
            self::assertSame('cannot_allow_duplicate_tuples_in_one_request', $refused->errorCode);
        }

        self::assertSame([], $this->stored());
    }

    public function testMoreTuplesThanOneWriteTakesAreRefusedAndNoneIsWritten(): void
    {
        $tuples = [];
        for ($index = 0; $index <= OpenFgaClient::MAX_TUPLES_PER_WRITE; ++$index) {
            $tuples[] = new TupleKey('user:u' . $index, 'member', 'tenant:t1');
        }

        try {
            $this->client->write($tuples);
            self::fail(sprintf('A Write of %d tuples passed.', count($tuples)));
        } catch (OpenFgaRequestRefused $refused) {
            self::assertSame(400, $refused->status);
            self::assertSame('exceeded_entity_limit', $refused->errorCode);
        }

        self::assertSame([], $this->stored());
    }

    /**
     * @return list<string>
     */
    private function stored(): array
    {
        $tuples = array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $this->client->read()->tuples);
        sort($tuples);

        return $tuples;
    }
}
