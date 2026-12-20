<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Integration\Schema;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Persistence\Schema\TenantSchemaGuard;
use GardenManager\Platform\Persistence\Tests\Fixture\Database;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantSchemaGuard::class)]
final class TenantSchemaGuardTest extends TestCase
{
    private const string SETTING = "NULLIF(current_setting('app.tenant_id', true), '')::uuid";
    private const string MATCH = 'tenant_id = ' . self::SETTING;
    private const string ROOT = '[{"schema":"guard","table":"root","rule":"tenant-root","reason":"Root tenant identifier"}]';
    private const string REPLAY = '[{"schema":"guard","table":"replay","rule":"nullable-idempotency-key","reason":"Keys outside a tenant"}]';
    private const string CELL = '[{"schema":"guard","table":"cell","rule":"nullable-tenant","reason":"Events outside a tenant"}]';

    private Connection $db;
    private TenantSchemaGuard $guard;

    protected function setUp(): void
    {
        $this->db = Database::owner();
        $this->db->beginTransaction();
        $this->db->executeStatement('CREATE SCHEMA guard');
        $this->guard = new TenantSchemaGuard($this->db);
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        $this->db->close();
    }

    public function testEachPartitionAndItsParentNeedTheirOwnProtection(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.events (tenant_id uuid, id uuid, month int, PRIMARY KEY (tenant_id, id, month))
                PARTITION BY RANGE (month);
            CREATE TABLE guard.current PARTITION OF guard.events DEFAULT PARTITION BY HASH (tenant_id);
            CREATE TABLE guard.leaf PARTITION OF guard.current FOR VALUES WITH (MODULUS 1, REMAINDER 0)
            SQL);
        $this->protect('guard.events');
        $this->protect('guard.current');
        $this->assertViolation('guard.leaf: missing ENABLE');
        $this->assertViolation('guard.leaf: missing FORCE');
        $this->assertViolation('guard.leaf: missing FOR ALL policy');
        $this->protect('guard.leaf');
        self::assertSame([], $this->violations());

        $this->db->executeStatement('ALTER TABLE guard.events NO FORCE ROW LEVEL SECURITY');
        $this->db->executeStatement('ALTER TABLE guard.current DISABLE ROW LEVEL SECURITY');
        $this->db->executeStatement('CREATE UNIQUE INDEX leaf_global ON guard.leaf (id)');
        self::assertSame([
            'guard.current: missing ENABLE ROW LEVEL SECURITY',
            'guard.events: missing FORCE ROW LEVEL SECURITY',
            'guard.leaf: UNIQUE index leaf_global must start with tenant_id',
        ], $this->violations());
    }

    public function testOnlyPartitionColumnsCanExtendPrimaryAndForeignKeys(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.events (tenant_id uuid, id uuid, month int, PRIMARY KEY (tenant_id, id, month))
                PARTITION BY RANGE (month);
            CREATE TABLE guard.january PARTITION OF guard.events FOR VALUES FROM (1) TO (2);
            CREATE TABLE guard.item (tenant_id uuid, id uuid, code int,
                PRIMARY KEY (tenant_id, id), UNIQUE (tenant_id, id, code));
            CREATE TABLE guard.link (tenant_id uuid, id uuid, event_id uuid, month int, PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, event_id, month) REFERENCES guard.events (tenant_id, id, month))
            SQL);
        foreach (['guard.events', 'guard.january', 'guard.item', 'guard.link'] as $name) {
            $this->protect($name);
        }
        self::assertSame([], $this->violations());

        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.link ADD CONSTRAINT extended FOREIGN KEY (tenant_id, event_id, month)
                REFERENCES guard.item (tenant_id, id, code);
            CREATE TABLE guard.extra (tenant_id uuid, id uuid, code int, PRIMARY KEY (tenant_id, id, code))
            SQL);
        $this->protect('guard.extra');
        $this->assertViolation('guard.link: FOREIGN KEY extended to guard.item');
        $this->assertViolation('guard.extra: expected PRIMARY KEY (tenant_id, id)');
    }

    public function testBothBranchesOfOnePolicyMustCompareTheTenant(): void
    {
        $this->db->executeStatement('CREATE TABLE guard.item (tenant_id uuid, id uuid, PRIMARY KEY (tenant_id, id))');
        $this->protect('guard.item');
        $this->db->executeStatement('ALTER POLICY isolation ON guard.item WITH CHECK (true)');
        $this->db->executeStatement('CREATE POLICY other ON guard.item USING (true) WITH CHECK (' . self::MATCH . ')');
        $this->assertViolation('guard.item: missing FOR ALL policy with both USING and WITH CHECK');
        $this->db->executeStatement('ALTER POLICY isolation ON guard.item WITH CHECK (' . self::MATCH . ' OR true)');
        $this->assertViolation('guard.item: missing FOR ALL policy');
        $this->db->executeStatement('DROP POLICY other ON guard.item');
        $this->db->executeStatement('DROP POLICY isolation ON guard.item');
        $this->db->executeStatement('CREATE POLICY read_only ON guard.item USING (' . self::MATCH . ')');
        $this->assertViolation('guard.item: missing FOR ALL policy');
    }

    public function testOnlyKeyColumnsCountAndTheTenantMustComeFirst(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.item (tenant_id uuid, id uuid, code text,
                PRIMARY KEY (id) INCLUDE (tenant_id), CONSTRAINT global_code UNIQUE (code));
            CREATE UNIQUE INDEX reversed ON guard.item (code, tenant_id);
            CREATE UNIQUE INDEX covering ON guard.item (code) INCLUDE (tenant_id);
            CREATE UNIQUE INDEX expression_key ON guard.item (lower(code));
            CREATE UNIQUE INDEX valid ON guard.item (tenant_id, lower(code));
            CREATE TABLE guard.other (id uuid PRIMARY KEY)
            SQL);
        $this->protect('guard.item');
        $violations = $this->violations();
        self::assertCount(5, $violations);
        $this->assertViolation('guard.item: expected PRIMARY KEY (tenant_id, id)');
        foreach (['global_code', 'reversed', 'covering', 'expression_key'] as $name) {
            self::assertContains("guard.item: UNIQUE index $name must start with tenant_id", $violations);
        }
    }

    public function testForeignKeysMapTenantToTenantAndReferenceToIdExceptAtTheRoot(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.root (tenant_id uuid PRIMARY KEY);
            CREATE TABLE guard.item (tenant_id uuid REFERENCES guard.root, id uuid, code uuid,
                PRIMARY KEY (tenant_id, id), UNIQUE (tenant_id, code));
            CREATE TABLE guard.child (tenant_id uuid, id uuid, item_id uuid, PRIMARY KEY (tenant_id, id),
                FOREIGN KEY (tenant_id, item_id) REFERENCES guard.item (tenant_id, id))
            SQL);
        foreach (['guard.root', 'guard.item', 'guard.child'] as $name) {
            $this->protect($name);
        }
        self::assertSame([], $this->violations(self::ROOT));
        $this->assertViolation('guard.root: expected PRIMARY KEY');
        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.child ADD CONSTRAINT wrong_root FOREIGN KEY (item_id) REFERENCES guard.root;
            ALTER TABLE guard.child ADD CONSTRAINT wrong_ref FOREIGN KEY (tenant_id, item_id) REFERENCES guard.item (tenant_id, code);
            ALTER TABLE guard.child ADD CONSTRAINT swapped FOREIGN KEY (item_id, tenant_id) REFERENCES guard.item (tenant_id, id);
            ALTER TABLE guard.item ADD UNIQUE (id);
            ALTER TABLE guard.child ADD CONSTRAINT single FOREIGN KEY (item_id) REFERENCES guard.item (id)
            SQL);
        foreach (['wrong_root', 'wrong_ref', 'swapped', 'single'] as $name) {
            $this->assertViolation("guard.child: FOREIGN KEY $name ", self::ROOT);
        }
    }

    public function testAnOptionalReferenceMatchesFullyAndItsTenantColumnIsCheckedAgainstTheTenant(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.root (tenant_id uuid PRIMARY KEY, item_tenant_id uuid, item_id uuid,
                CONSTRAINT root_item_tenant CHECK (item_tenant_id = tenant_id));
            CREATE TABLE guard.item (tenant_id uuid, id uuid, PRIMARY KEY (tenant_id, id));
            ALTER TABLE guard.root ADD CONSTRAINT root_item FOREIGN KEY (item_tenant_id, item_id)
                REFERENCES guard.item (tenant_id, id) MATCH FULL;
            CREATE TABLE guard.child (tenant_id uuid, id uuid, item_tenant_id uuid, item_id uuid, PRIMARY KEY (tenant_id, id),
                CONSTRAINT child_item_tenant CHECK (item_tenant_id = tenant_id),
                CONSTRAINT child_item FOREIGN KEY (item_tenant_id, item_id) REFERENCES guard.item (tenant_id, id) MATCH FULL);
            CREATE TABLE guard.events (tenant_id uuid, id uuid, month int, item_tenant_id uuid, item_id uuid,
                PRIMARY KEY (tenant_id, id, month), CHECK (item_tenant_id = tenant_id),
                FOREIGN KEY (item_tenant_id, item_id) REFERENCES guard.item (tenant_id, id) MATCH FULL) PARTITION BY RANGE (month);
            CREATE TABLE guard.january PARTITION OF guard.events FOR VALUES FROM (1) TO (2)
            SQL);
        foreach (['guard.root', 'guard.item', 'guard.child', 'guard.events', 'guard.january'] as $name) {
            $this->protect($name);
        }
        self::assertSame([], $this->violations(self::ROOT));

        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.child DROP CONSTRAINT child_item_tenant,
                ADD CONSTRAINT child_item_tenant CHECK (item_tenant_id IS NULL OR item_tenant_id = tenant_id),
                ADD CONSTRAINT simple FOREIGN KEY (item_tenant_id, item_id) REFERENCES guard.item (tenant_id, id);
            ALTER TABLE guard.root DROP CONSTRAINT root_item_tenant
            SQL);
        self::assertSame([
            'guard.child: FOREIGN KEY child_item to guard.item over item_tenant_id needs CHECK (item_tenant_id = tenant_id), enforced and valid',
            'guard.child: FOREIGN KEY simple to guard.item over item_tenant_id must be MATCH FULL',
            'guard.child: FOREIGN KEY simple to guard.item over item_tenant_id needs CHECK (item_tenant_id = tenant_id), enforced and valid',
            'guard.root: FOREIGN KEY root_item to guard.item over item_tenant_id needs CHECK (item_tenant_id = tenant_id), enforced and valid',
        ], $this->violations(self::ROOT));
    }

    public function testTheCheckAndTheForeignKeyOfAnOptionalReferenceAreEnforcedAndValid(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.item (tenant_id uuid, id uuid, PRIMARY KEY (tenant_id, id));
            CREATE TABLE guard.child (tenant_id uuid, id uuid, item_tenant_id uuid, item_id uuid, PRIMARY KEY (tenant_id, id),
                CONSTRAINT child_item FOREIGN KEY (item_tenant_id, item_id) REFERENCES guard.item (tenant_id, id) MATCH FULL);
            ALTER TABLE guard.child ADD CONSTRAINT child_item_tenant CHECK (item_tenant_id = tenant_id) NOT ENFORCED
            SQL);
        $this->protect('guard.item');
        $this->protect('guard.child');
        $needsCheck = 'guard.child: FOREIGN KEY child_item to guard.item over item_tenant_id needs CHECK (item_tenant_id = tenant_id), enforced and valid';
        self::assertSame([$needsCheck], $this->violations());

        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.child DROP CONSTRAINT child_item_tenant;
            ALTER TABLE guard.child ADD CONSTRAINT child_item_tenant CHECK (item_tenant_id = tenant_id) NOT VALID
            SQL);
        self::assertSame([$needsCheck], $this->violations());

        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.child VALIDATE CONSTRAINT child_item_tenant;
            ALTER TABLE guard.child ADD CONSTRAINT unenforced FOREIGN KEY (item_tenant_id, item_id)
                REFERENCES guard.item (tenant_id, id) MATCH FULL NOT ENFORCED;
            ALTER TABLE guard.child ADD CONSTRAINT unvalidated FOREIGN KEY (item_tenant_id, item_id)
                REFERENCES guard.item (tenant_id, id) MATCH FULL NOT VALID
            SQL);
        self::assertSame([
            'guard.child: FOREIGN KEY unenforced to guard.item must be enforced and valid',
            'guard.child: FOREIGN KEY unvalidated to guard.item must be enforced and valid',
        ], $this->violations());
    }

    public function testEveryForeignKeyOfATenantTableIsEnforcedAndValid(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.account (id uuid PRIMARY KEY);
            CREATE TABLE guard.root (tenant_id uuid PRIMARY KEY, account_id uuid,
                CONSTRAINT root_account FOREIGN KEY (account_id) REFERENCES guard.account);
            CREATE TABLE guard.item (tenant_id uuid, id uuid, PRIMARY KEY (tenant_id, id));
            CREATE TABLE guard.child (tenant_id uuid, id uuid, item_id uuid, account_id uuid, PRIMARY KEY (tenant_id, id),
                CONSTRAINT child_root FOREIGN KEY (tenant_id) REFERENCES guard.root,
                CONSTRAINT child_item FOREIGN KEY (tenant_id, item_id) REFERENCES guard.item (tenant_id, id),
                CONSTRAINT child_account FOREIGN KEY (account_id) REFERENCES guard.account);
            CREATE TABLE guard.cell (id uuid PRIMARY KEY, tenant_id uuid, account_id uuid,
                CONSTRAINT cell_account FOREIGN KEY (account_id) REFERENCES guard.account);
            CREATE TABLE guard.replay (id uuid PRIMARY KEY, tenant_id uuid DEFAULT NULLIF(current_setting('app.tenant_id', true), '')::uuid,
                principal text, idempotency_key text, account_id uuid,
                CONSTRAINT replay_key UNIQUE NULLS NOT DISTINCT (tenant_id, principal, idempotency_key),
                CONSTRAINT replay_account FOREIGN KEY (account_id) REFERENCES guard.account)
            SQL);
        foreach (['guard.root', 'guard.item', 'guard.child'] as $name) {
            $this->protect($name);
        }
        $this->protect('guard.cell', 'tenant_id IS NOT DISTINCT FROM ' . self::SETTING);
        $this->protect('guard.replay', 'tenant_id IS NOT DISTINCT FROM ' . self::SETTING);
        $exceptions = '[' . implode(',', array_map(static fn(string $json): string => substr($json, 1, -1), [self::ROOT, self::CELL, self::REPLAY])) . ']';
        self::assertSame([], $this->violations($exceptions));

        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.root
                ADD CONSTRAINT root_unenforced FOREIGN KEY (account_id) REFERENCES guard.account NOT ENFORCED,
                ADD CONSTRAINT root_unvalidated FOREIGN KEY (account_id) REFERENCES guard.account NOT VALID;
            ALTER TABLE guard.child
                ADD CONSTRAINT root_unenforced FOREIGN KEY (tenant_id) REFERENCES guard.root NOT ENFORCED,
                ADD CONSTRAINT root_unvalidated FOREIGN KEY (tenant_id) REFERENCES guard.root NOT VALID,
                ADD CONSTRAINT item_unenforced FOREIGN KEY (tenant_id, item_id) REFERENCES guard.item (tenant_id, id) NOT ENFORCED,
                ADD CONSTRAINT item_unvalidated FOREIGN KEY (tenant_id, item_id) REFERENCES guard.item (tenant_id, id) NOT VALID,
                ADD CONSTRAINT account_unenforced FOREIGN KEY (account_id) REFERENCES guard.account NOT ENFORCED,
                ADD CONSTRAINT account_unvalidated FOREIGN KEY (account_id) REFERENCES guard.account NOT VALID;
            ALTER TABLE guard.cell
                ADD CONSTRAINT cell_unenforced FOREIGN KEY (account_id) REFERENCES guard.account NOT ENFORCED,
                ADD CONSTRAINT cell_unvalidated FOREIGN KEY (account_id) REFERENCES guard.account NOT VALID;
            ALTER TABLE guard.replay
                ADD CONSTRAINT replay_unenforced FOREIGN KEY (account_id) REFERENCES guard.account NOT ENFORCED,
                ADD CONSTRAINT replay_unvalidated FOREIGN KEY (account_id) REFERENCES guard.account NOT VALID
            SQL);
        self::assertSame([
            'guard.cell: FOREIGN KEY cell_unenforced to guard.account must be enforced and valid',
            'guard.cell: FOREIGN KEY cell_unvalidated to guard.account must be enforced and valid',
            'guard.child: FOREIGN KEY account_unenforced to guard.account must be enforced and valid',
            'guard.child: FOREIGN KEY account_unvalidated to guard.account must be enforced and valid',
            'guard.child: FOREIGN KEY item_unenforced to guard.item must be enforced and valid',
            'guard.child: FOREIGN KEY item_unvalidated to guard.item must be enforced and valid',
            'guard.child: FOREIGN KEY root_unenforced to guard.root must be enforced and valid',
            'guard.child: FOREIGN KEY root_unvalidated to guard.root must be enforced and valid',
            'guard.replay: FOREIGN KEY replay_unenforced to guard.account must be enforced and valid',
            'guard.replay: FOREIGN KEY replay_unvalidated to guard.account must be enforced and valid',
            'guard.root: FOREIGN KEY root_unenforced to guard.account must be enforced and valid',
            'guard.root: FOREIGN KEY root_unvalidated to guard.account must be enforced and valid',
        ], $this->violations($exceptions));

        $this->db->executeStatement(<<<'SQL'
            ALTER TABLE guard.root ALTER CONSTRAINT root_unenforced ENFORCED, VALIDATE CONSTRAINT root_unvalidated;
            ALTER TABLE guard.child
                ALTER CONSTRAINT root_unenforced ENFORCED,
                ALTER CONSTRAINT item_unenforced ENFORCED,
                ALTER CONSTRAINT account_unenforced ENFORCED,
                VALIDATE CONSTRAINT root_unvalidated,
                VALIDATE CONSTRAINT item_unvalidated,
                VALIDATE CONSTRAINT account_unvalidated;
            ALTER TABLE guard.cell ALTER CONSTRAINT cell_unenforced ENFORCED, VALIDATE CONSTRAINT cell_unvalidated;
            ALTER TABLE guard.replay ALTER CONSTRAINT replay_unenforced ENFORCED, VALIDATE CONSTRAINT replay_unvalidated
            SQL);
        self::assertSame([], $this->violations($exceptions));
    }

    public function testAKeyIsReportedOnEachPartitionOfItsTableOnceForAPartitionedTargetAndForAPartitionItRefersTo(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.item (tenant_id uuid, id uuid, PRIMARY KEY (tenant_id, id));
            CREATE TABLE guard.events (tenant_id uuid, id uuid, month int, item_id uuid, PRIMARY KEY (tenant_id, id, month))
                PARTITION BY RANGE (month);
            CREATE TABLE guard.january PARTITION OF guard.events FOR VALUES FROM (1) TO (2);
            CREATE TABLE guard.february PARTITION OF guard.events FOR VALUES FROM (2) TO (3);
            CREATE TABLE guard.link (tenant_id uuid, id uuid, event_id uuid, month int, PRIMARY KEY (tenant_id, id));
            ALTER TABLE guard.events ADD CONSTRAINT events_item FOREIGN KEY (tenant_id, item_id)
                REFERENCES guard.item (tenant_id, id) NOT ENFORCED;
            ALTER TABLE guard.link ADD CONSTRAINT link_event FOREIGN KEY (tenant_id, event_id, month)
                REFERENCES guard.events (tenant_id, id, month) NOT VALID;
            ALTER TABLE guard.link ADD CONSTRAINT link_january FOREIGN KEY (tenant_id, event_id, month)
                REFERENCES guard.january (tenant_id, id, month) NOT VALID
            SQL);
        foreach (['guard.item', 'guard.events', 'guard.january', 'guard.february', 'guard.link'] as $name) {
            $this->protect($name);
        }
        self::assertSame([
            'guard.events: FOREIGN KEY events_item to guard.item must be enforced and valid',
            'guard.february: FOREIGN KEY events_item to guard.item must be enforced and valid',
            'guard.january: FOREIGN KEY events_item to guard.item must be enforced and valid',
            'guard.link: FOREIGN KEY link_event to guard.events must be enforced and valid',
            'guard.link: FOREIGN KEY link_january to guard.january must be enforced and valid',
        ], $this->violations());
    }

    public function testATableWithRowsOfNoTenantHasNoOptionalReference(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.item (tenant_id uuid, id uuid, PRIMARY KEY (tenant_id, id));
            CREATE TABLE guard.cell (id uuid PRIMARY KEY, tenant_id uuid, item_tenant_id uuid, item_id uuid,
                CHECK (item_tenant_id = tenant_id),
                CONSTRAINT cell_item FOREIGN KEY (item_tenant_id, item_id) REFERENCES guard.item (tenant_id, id) MATCH FULL)
            SQL);
        $this->protect('guard.item');
        $this->protect('guard.cell', 'tenant_id IS NOT DISTINCT FROM ' . self::SETTING);
        self::assertSame(
            ['guard.cell: FOREIGN KEY cell_item to guard.item must map (tenant_id, <reference>, ...) to (tenant_id, id, ...)'],
            $this->violations(self::CELL),
        );
    }

    public function testTheReplayExceptionStillRequiresTheExactPolicyAndKey(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.replay (id uuid PRIMARY KEY, tenant_id uuid DEFAULT NULLIF(current_setting('app.tenant_id', true), '')::uuid,
                principal text, idempotency_key text, CONSTRAINT replay_key UNIQUE NULLS NOT DISTINCT (tenant_id, principal, idempotency_key))
            SQL);
        $this->protect('guard.replay', 'tenant_id IS NOT DISTINCT FROM ' . self::SETTING);
        self::assertSame([], $this->violations(self::REPLAY));
        $this->assertViolation('guard.replay: expected PRIMARY KEY');
        $this->assertViolation('guard.replay: missing FOR ALL policy');

        $this->db->executeStatement('ALTER POLICY isolation ON guard.replay USING (' . self::MATCH . ')');
        $this->db->executeStatement('ALTER TABLE guard.replay NO FORCE ROW LEVEL SECURITY');
        $this->db->executeStatement('ALTER TABLE guard.replay DROP CONSTRAINT replay_key, ALTER COLUMN tenant_id DROP DEFAULT');
        $this->db->executeStatement('CREATE UNIQUE INDEX unscoped ON guard.replay (principal)');
        foreach (['missing FORCE', 'missing FOR ALL policy', 'expected nullable', 'expected UNIQUE NULLS NOT DISTINCT', 'UNIQUE index unscoped'] as $message) {
            $this->assertViolation("guard.replay: $message", self::REPLAY);
        }
    }

    public function testATableWithRowsOfNoTenantNeedsTheNullSafePolicyAKeyOfItsOwnAndNullSafeUniqueness(): void
    {
        $this->db->executeStatement(<<<'SQL'
            CREATE TABLE guard.cell (id uuid PRIMARY KEY, tenant_id uuid, aggregate uuid, version int,
                CONSTRAINT cell_version UNIQUE NULLS NOT DISTINCT (tenant_id, aggregate, version))
            SQL);
        $this->db->executeStatement('CREATE INDEX cell_aggregate ON guard.cell (aggregate) WHERE version > 1');
        $this->protect('guard.cell', 'tenant_id IS NOT DISTINCT FROM ' . self::SETTING);
        self::assertSame([], $this->violations(self::CELL));
        $this->assertViolation('guard.cell: expected PRIMARY KEY');
        $this->assertViolation('guard.cell: missing FOR ALL policy');

        $this->db->executeStatement('ALTER POLICY isolation ON guard.cell WITH CHECK (' . self::MATCH . ')');
        $this->db->executeStatement('ALTER TABLE guard.cell DROP CONSTRAINT cell_version, ALTER COLUMN tenant_id SET NOT NULL');
        $this->db->executeStatement('CREATE UNIQUE INDEX cell_nulls_distinct ON guard.cell (tenant_id, aggregate, version)');
        $this->db->executeStatement('CREATE UNIQUE INDEX cell_unscoped ON guard.cell (aggregate) NULLS NOT DISTINCT');
        self::assertSame([
            'guard.cell: UNIQUE index cell_nulls_distinct must be NULLS NOT DISTINCT',
            'guard.cell: UNIQUE index cell_unscoped must start with tenant_id',
            'guard.cell: expected nullable tenant_id',
            "guard.cell: missing FOR ALL policy with both USING and WITH CHECK (NOT (tenant_id IS DISTINCT FROM (NULLIF(current_setting('app.tenant_id'::text, true), ''::text))::uuid))",
        ], $this->violations(self::CELL));
    }

    public function testAnExceptionCannotOutliveItsTable(): void
    {
        $this->assertViolation('guard.root: exception tenant-root has no tenant table', self::ROOT);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidExceptions(): iterable
    {
        yield 'no reason' => ['[{"schema":"guard","table":"root","rule":"tenant-root"}]', 'non-blank reason'];
        yield 'blank reason' => ['[{"schema":"guard","table":"root","rule":"tenant-root","reason":" \t "}]', 'non-blank reason'];
        yield 'unknown rule' => [str_replace('tenant-root', 'skip', self::ROOT), 'Unknown rule'];
        yield 'duplicate' => [substr(self::ROOT, 0, -1) . ',' . substr(self::ROOT, 1), 'Duplicate table'];
        yield 'object' => ['{}', 'JSON list'];
    }

    #[DataProvider('invalidExceptions')]
    public function testInvalidExceptionsFail(string $json, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($message);
        $this->guard->violations($json);
    }

    /**
     * The violations in the schema of the test; the tables other tests of platform_test leave elsewhere do not count.
     *
     * @return list<string>
     */
    private function violations(string $exceptions = '[]'): array
    {
        return array_values(array_filter($this->guard->violations($exceptions), static fn(string $message): bool => str_starts_with($message, 'guard.')));
    }

    private function protect(string $table, string $expression = self::MATCH): void
    {
        $this->db->executeStatement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
        $this->db->executeStatement("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
        $this->db->executeStatement("CREATE POLICY isolation ON $table USING ($expression) WITH CHECK ($expression)");
    }

    private function assertViolation(string $message, string $exceptions = '[]'): void
    {
        self::assertStringContainsString($message, implode("\n", $this->violations($exceptions)));
    }
}
