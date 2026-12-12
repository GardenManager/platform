<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit\Exception;

use GardenManager\Platform\Persistence\Exception\StatementOutsideTransaction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(StatementOutsideTransaction::class)]
final class StatementOutsideTransactionTest extends TestCase
{
    public function testTheMessageNamesTheStatementOnOneLine(): void
    {
        self::assertSame(
            'The tenant connection refuses "SELECT id FROM example WHERE tenant_id = ?" outside a transaction; run it inside a request or in TenantTransaction::run().',
            StatementOutsideTransaction::refused("SELECT id\n  FROM example\n  WHERE tenant_id = ?")->getMessage(),
        );
    }

    public function testALongStatementIsCut(): void
    {
        $message = StatementOutsideTransaction::refused('SELECT ' . str_repeat('a, ', 100) . 'b FROM example')->getMessage();

        self::assertStringContainsString('"SELECT a, a, ', $message);
        self::assertStringContainsString('…" outside a transaction', $message);
        self::assertStringNotContainsString('FROM example', $message);
    }
}
