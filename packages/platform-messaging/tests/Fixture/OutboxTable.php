<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Tests\Fixture;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\DBAL\Types\Types;
use GardenManager\Platform\Persistence\System\SystemConnection;
use GardenManager\Platform\Persistence\System\SystemConnectionFactory;
use LogicException;
use Symfony\Component\Uid\Ulid;
use Throwable;

/**
 * The outbox of the service template in platform_test, created by platform_owner, written by platform_app in a
 * tenant transaction, or outside every tenant for an event of no tenant, and read by platform_system, as in a service.
 */
final class OutboxTable
{
    public const string TOPIC = 'audit.events.v1';
    public const string TYPE = 'audit.sample.recorded.v1';
    public const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    /**
     * Creates the table again, empty.
     */
    public static function create(): void
    {
        $table = Table::editor()
            ->setUnquotedName('outbox')
            ->setColumns(
                Column::editor()->setUnquotedName('tenant_id')->setTypeName(Types::GUID)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('id')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::BIGINT)->setAutoincrement(true)->create(),
                Column::editor()->setUnquotedName('aggregatetype')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('aggregateid')->setTypeName(Types::GUID)->create(),
                Column::editor()->setUnquotedName('aggregate_version')->setTypeName(Types::INTEGER)->create(),
                Column::editor()->setUnquotedName('type')->setTypeName(Types::STRING)->setLength(255)->create(),
                Column::editor()->setUnquotedName('topic')->setTypeName(Types::STRING)->setLength(249)->create(),
                Column::editor()->setUnquotedName('payload')->setTypeName(Types::JSON)->create(),
                Column::editor()->setUnquotedName('traceparent')->setTypeName(Types::STRING)->setLength(55)->create(),
                Column::editor()->setUnquotedName('created_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->create(),
                Column::editor()->setUnquotedName('published_at')->setTypeName(Types::DATETIMETZ_IMMUTABLE)->setNotNull(false)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
            ->setIndexes(
                Index::editor()->setUnquotedName('outbox_pending')->setUnquotedColumnNames('position')->setPredicate('published_at IS NULL')->create(),
                Index::editor()->setUnquotedName('outbox_published')->setUnquotedColumnNames('position')->setPredicate('published_at IS NOT NULL')->create(),
            )
            ->create();

        $owner = self::owner();
        try {
            $platform = $owner->getDatabasePlatform();
            foreach ([
                'DROP TABLE IF EXISTS outbox',
                ...$platform->getCreateTableSQL($table),
                'ALTER TABLE outbox ALTER COLUMN position SET GENERATED ALWAYS',
                'ALTER TABLE outbox ADD CONSTRAINT outbox_aggregate_version UNIQUE NULLS NOT DISTINCT (tenant_id, aggregateid, aggregate_version)',
                'ALTER TABLE outbox ENABLE ROW LEVEL SECURITY',
                'ALTER TABLE outbox FORCE ROW LEVEL SECURITY',
                <<<'SQL'
                    CREATE POLICY tenant_isolation ON outbox
                        USING (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                        WITH CHECK (tenant_id IS NOT DISTINCT FROM NULLIF(current_setting('app.tenant_id', true), '')::uuid)
                    SQL,
                'REVOKE UPDATE, DELETE ON outbox FROM platform_app',
            ] as $statement) {
                $owner->executeStatement($statement);
            }
        } finally {
            $owner->close();
        }
    }

    /**
     * platform_owner, which creates the tables.
     */
    public static function owner(): Connection
    {
        return self::connect('PLATFORM_TEST_OWNER_DATABASE_URL');
    }

    /**
     * platform_app, which writes outbox rows only inside a tenant transaction.
     */
    public static function app(): Connection
    {
        return self::connect('PLATFORM_TEST_DATABASE_URL');
    }

    public static function system(): SystemConnection
    {
        return SystemConnectionFactory::create(self::url('PLATFORM_TEST_SYSTEM_DATABASE_URL'));
    }

    /**
     * Begins a tenant transaction on $app, or one outside every tenant, as the middleware of the tenant connection does.
     */
    public static function begin(Connection $app, ?Ulid $tenant): void
    {
        $app->beginTransaction();
        $app->executeQuery("SELECT set_config('app.tenant_id', ?, true)", [$tenant?->toRfc4122() ?? '']);
    }

    /**
     * Inserts the event of version $version of the aggregate in the tenant transaction open on $app, and answers its id;
     * with $bytes, a reason in its data makes its JSON that long.
     */
    public static function insert(Connection $app, Ulid $tenant, Ulid $aggregate, int $version, ?DateTimeImmutable $createdAt = null, ?int $bytes = null): Ulid
    {
        $id = new Ulid();
        $createdAt ??= new DateTimeImmutable();
        $app->insert('outbox', [
            'tenant_id' => $tenant->toRfc4122(),
            'id' => $id->toRfc4122(),
            'aggregatetype' => 'sample',
            'aggregateid' => $aggregate->toRfc4122(),
            'aggregate_version' => $version,
            'type' => self::TYPE,
            'topic' => self::TOPIC,
            'payload' => self::payload($id, $tenant, $aggregate, $version, $createdAt, $bytes),
            'traceparent' => self::TRACEPARENT,
            'created_at' => $createdAt,
        ], ['created_at' => Types::DATETIMETZ_IMMUTABLE]);

        return $id;
    }

    /**
     * The JSON of the event that insert() stores; with $bytes, a reason in its data makes it that long.
     */
    public static function payload(Ulid $id, Ulid $tenant, Ulid $aggregate, int $version, DateTimeImmutable $createdAt, ?int $bytes = null): string
    {
        $event = [
            'specversion' => '1.0',
            'type' => self::TYPE,
            'source' => 'urn:gm:audit',
            'subject' => $aggregate->toRfc4122(),
            'id' => $id->toBase32(),
            'time' => $createdAt->format(DATE_RFC3339),
            'datacontenttype' => 'application/json',
            'tenant' => $tenant->toBase32(),
            'actor' => 'service:relay-check',
            'aggregateversion' => $version,
            'traceparent' => self::TRACEPARENT,
            'data' => ['resourceId' => $aggregate->toBase32()],
        ];
        if (null !== $bytes) {
            $event['data']['details'] = ['reason' => ''];
            $padding = $bytes - strlen(json_encode($event, JSON_THROW_ON_ERROR));
            if ($padding < 0) {
                throw new LogicException(sprintf('An event cannot be shorter than %d bytes.', $bytes - $padding));
            }
            $event['data']['details']['reason'] = str_repeat('x', $padding);
        }

        return json_encode($event, JSON_THROW_ON_ERROR);
    }

    /**
     * Writes one event in a tenant transaction of its own.
     */
    public static function write(Connection $app, Ulid $tenant, Ulid $aggregate, int $version, ?DateTimeImmutable $createdAt = null, ?int $bytes = null): Ulid
    {
        self::begin($app, $tenant);
        try {
            $id = self::insert($app, $tenant, $aggregate, $version, $createdAt, $bytes);
            $app->commit();
        } catch (Throwable $exception) {
            $app->rollBack();

            throw $exception;
        }

        return $id;
    }

    private static function connect(string $variable): Connection
    {
        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse(self::url($variable)));
    }

    private static function url(string $variable): string
    {
        $url = getenv($variable);
        if (!is_string($url) || '' === $url) {
            throw new LogicException(sprintf('%s is not set; run the tests through make test.', $variable));
        }

        return $url;
    }
}
