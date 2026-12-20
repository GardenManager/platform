<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\Exception\OpenFgaRequestRefused;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Testing\TestStores;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\TupleFilter;
use GardenManager\Platform\Authz\TupleKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenFgaClient::class)]
#[CoversClass(TestStores::class)]
final class OpenFgaClientTest extends TestCase
{
    private OpenFgaSettings $settings;
    private OpenFgaClient $client;

    protected function setUp(): void
    {
        $this->settings = TestOpenFga::stores()->create('platform-authz-client', TestOpenFga::model());
        $this->client = TestOpenFga::client($this->settings);
    }

    protected function tearDown(): void
    {
        TestOpenFga::stores()->delete($this->settings);
    }

    public function testCheckEvaluatesTheModel(): void
    {
        $this->client->write([
            new TupleKey('user:alice', 'member', 'tenant:t1'),
            new TupleKey('organization:o1', 'organization', 'tenant:t2'),
            new TupleKey('user:bob', 'admin', 'organization:o1'),
        ]);

        self::assertTrue($this->client->check(new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1')));
        self::assertFalse($this->client->check(new TupleKey('user:alice', 'can_view_tenant', 'tenant:t2')));
        self::assertTrue($this->client->check(new TupleKey('user:bob', 'can_view_tenant', 'tenant:t2')));
        self::assertFalse($this->client->check(new TupleKey('user:bob', 'can_view_tenant', 'tenant:t1')));
    }

    public function testBatchCheckAnswersEveryTupleInItsOrderAcrossSeveralRequests(): void
    {
        $members = [];
        $checks = [];
        for ($index = 0; $index < 2 * OpenFgaClient::MAX_CHECKS_PER_BATCH + 20; ++$index) {
            if (0 === $index % 3) {
                $members[] = new TupleKey('user:u' . $index, 'member', 'tenant:t1');
            }
            $checks[] = new TupleKey('user:u' . $index, 'can_view_tenant', 'tenant:t1');
        }
        $this->client->write($members);

        $allowed = $this->client->batchCheck($checks);

        self::assertSame(array_map(static fn(int $index): bool => 0 === $index % 3, array_keys($checks)), $allowed);
    }

    public function testBatchCheckFailsAsAWholeForOneInvalidCheck(): void
    {
        try {
            $this->client->batchCheck([new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1'), new TupleKey('user:alice', 'owner', 'tenant:t1')]);
            self::fail('A check of a relation the model does not define passed.');
        } catch (OpenFgaRequestRefused $refused) {
            self::assertSame('validation_error', $refused->errorCode);
            self::assertSame('BatchCheck', $refused->operation);
        }
    }

    public function testReadPagesThroughTheStoredTuples(): void
    {
        $tuples = [];
        for ($index = 0; $index < 5; ++$index) {
            $tuples[] = new TupleKey('user:u' . $index, 'member', 'tenant:t1');
        }
        $this->client->write([...$tuples, new TupleKey('user:u0', 'member', 'tenant:t2')]);

        $read = [];
        $token = null;
        $pages = 0;
        do {
            $page = $this->client->read(new TupleFilter('tenant:t1'), 2, $token);
            self::assertLessThanOrEqual(2, count($page->tuples));
            $read = [...$read, ...$page->tuples];
            $token = $page->continuationToken;
            ++$pages;
        } while (null !== $token);

        self::assertSame(3, $pages);
        self::assertEqualsCanonicalizing(array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $tuples), array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $read));
        self::assertEqualsCanonicalizing(
            ['tenant:t1#member@user:u0', 'tenant:t2#member@user:u0'],
            array_map(static fn(TupleKey $tuple): string => $tuple->toString(), $this->client->read(new TupleFilter('tenant:', 'member', 'user:u0'))->tuples),
        );
        self::assertCount(6, $this->client->read()->tuples);
    }

    public function testEveryCallUsesTheModelOfItsSettingsAndNotTheLatest(): void
    {
        $this->client->write([new TupleKey('user:alice', 'member', 'tenant:t1')]);
        $latest = TestOpenFga::stores()->writeModel($this->settings->storeId, TestOpenFga::model('model-admins-only'));
        $onLatest = TestOpenFga::client(new OpenFgaSettings($this->settings->apiUrl, $this->settings->storeId, $latest));
        $question = new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1');

        self::assertTrue($this->client->check($question));
        self::assertSame([true], $this->client->batchCheck([$question]));
        self::assertFalse($onLatest->check($question));
        self::assertSame([false], $onLatest->batchCheck([$question]));
    }

    public function testAModelTheStoreDoesNotHaveIsRefused(): void
    {
        $client = TestOpenFga::client(new OpenFgaSettings($this->settings->apiUrl, $this->settings->storeId, '01KZZZZZZZZZZZZZZZZZZZZZZZ'));

        try {
            $client->check(new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1'));
            self::fail('A check of an unknown model passed.');
        } catch (OpenFgaRequestRefused $refused) {
            self::assertSame(400, $refused->status);
            self::assertSame('authorization_model_not_found', $refused->errorCode);
        }
    }
}
