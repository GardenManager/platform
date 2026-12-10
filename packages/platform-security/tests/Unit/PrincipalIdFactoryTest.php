<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Tests\Unit;

use GardenManager\Platform\Security\PrincipalIdFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrincipalIdFactory::class)]
final class PrincipalIdFactoryTest extends TestCase
{
    private const string CELL_NAMESPACE = '9c1f4f5e-6a0b-4f0e-8d2a-3b7c5e1d9a42';

    /**
     * Computed independently with Python's uuid.uuid5().
     *
     * @return iterable<string, array{string, string}>
     */
    public static function subjects(): iterable
    {
        yield 'a user UUID' => ['0ddad972-3f5b-4f6a-9b9e-1a2b3c4d5e6f', '7e37d964-a50f-52ea-bd6d-b359bd5b4559'];
        yield 'any other string' => ['alice@example.com', 'bd3df632-24b0-5f38-9c25-b210cf27ec26'];
    }

    #[DataProvider('subjects')]
    public function testDerivesTheUuidV5OfTheSubjectInTheCellNamespace(string $subject, string $expected): void
    {
        $id = new PrincipalIdFactory(self::CELL_NAMESPACE)->fromSubject($subject);

        self::assertSame($expected, $id->toRfc4122());
    }

    public function testTheSameSubjectGivesTheSameId(): void
    {
        self::assertTrue(
            new PrincipalIdFactory(self::CELL_NAMESPACE)->fromSubject('subject')
                ->equals(new PrincipalIdFactory(strtoupper(self::CELL_NAMESPACE))->fromSubject('subject')),
        );
    }

    public function testAnotherCellGivesAnotherId(): void
    {
        self::assertFalse(
            new PrincipalIdFactory(self::CELL_NAMESPACE)->fromSubject('subject')
                ->equals(new PrincipalIdFactory('0c275d7d-a690-4c05-880a-e5cb7243c36e')->fromSubject('subject')),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNamespaces(): iterable
    {
        yield 'empty' => [''];
        yield 'not a UUID' => ['cell-1'];
        yield 'nil' => ['00000000-0000-0000-0000-000000000000'];
    }

    #[DataProvider('invalidNamespaces')]
    public function testRefusesANamespaceThatIsNotAUuid(string $namespace): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PrincipalIdFactory($namespace);
    }

    public function testRefusesAnEmptySubject(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PrincipalIdFactory(self::CELL_NAMESPACE)->fromSubject('');
    }
}
