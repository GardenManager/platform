<?php

declare(strict_types=1);

namespace GardenManager\Platform\Tenancy\Tests\Unit\PHPStan;

use GardenManager\Platform\Tenancy\PHPStan\RepositoryTenantRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @extends RuleTestCase<RepositoryTenantRule>
 */
#[CoversClass(RepositoryTenantRule::class)]
final class RepositoryTenantRuleTest extends RuleTestCase
{
    private const string FIXTURE = 'GardenManager\Platform\Tenancy\Tests\Fixture\PHPStan\\';

    public function testAcceptsTheTenantFirstAndTheDeclaredExceptions(): void
    {
        $this->analyse(self::files('Plant', 'PlantRepository', 'SweepRepository', 'AccountRepository', 'DoctrineAccountRepository'), [
            ['#[CrossTenant] on ' . self::FIXTURE . 'SweepRepository::blank() needs a non-empty constant reason.', 16],
        ]);
    }

    public function testReportsEveryMethodOfARepositoryThatTakesNoTenantFirst(): void
    {
        $this->analyse(self::files('Plant', 'Note', 'UnscopedRepository'), [
            [self::missing('UnscopedRepository::find'), 11],
            [self::missing('UnscopedRepository::all'), 13],
            [self::missing('UnscopedRepository::named'), 15],
            [self::missing('UnscopedRepository::maybe'), 17],
            [self::missing('UnscopedRepository::add'), 19],
        ]);
    }

    public function testAnImplementationInheritsTheDeclarationsOfItsInterfaceButNotForANewMethod(): void
    {
        $this->analyse(self::files('SweepRepository', 'DoctrineSweepRepository'), [
            ['#[CrossTenant] on ' . self::FIXTURE . 'SweepRepository::blank() needs a non-empty constant reason.', 16],
            [self::missing('DoctrineSweepRepository::unscoped'), 25],
        ]);
    }

    public function testReportsTheMethodsARepositoryInheritsOrTakesFromATraitOnItsClass(): void
    {
        $this->analyse(self::files('Plant', 'PlantFinder', 'FindsEverything', 'InheritingRepository', 'SpeciesRepository'), [
            [self::FIXTURE . 'InheritingRepository::findAll(), which it inherits or takes from a trait, must take the tenant first, as Ulid $tenantId or an entity whose tenantId() returns it, or declare #[CrossTenant] with a reason.', 7],
            [self::FIXTURE . 'InheritingRepository::everything(), which it inherits or takes from a trait, must take the tenant first, as Ulid $tenantId or an entity whose tenantId() returns it, or declare #[CrossTenant] with a reason.', 7],
        ]);
    }

    public function testReportsTheMethodsAnInterfaceInheritsFromAnotherInterface(): void
    {
        $this->analyse(self::files('Plant', 'PlantLookup', 'LookupRepository'), [
            [self::FIXTURE . 'LookupRepository::findOne(), which it inherits or takes from a trait, must take the tenant first, as Ulid $tenantId or an entity whose tenantId() returns it, or declare #[CrossTenant] with a reason.', 7],
        ]);
    }

    public function testReportsTheBlankReasonOfACrossTenantMethodOfATrait(): void
    {
        $this->analyse(self::files('Plant', 'SweepsBlankly', 'BlankSweepRepository'), [
            ['#[CrossTenant] on ' . self::FIXTURE . 'BlankSweepRepository::sweep(), which it inherits or takes from a trait, needs a non-empty constant reason.', 7],
        ]);
    }

    public function testReportsABlankReasonAndACrossTenantMethodOutsideARepository(): void
    {
        $this->analyse(self::files('BlankReasonRepository', 'SweepService'), [
            ['#[TenantLess] on ' . self::FIXTURE . 'BlankReasonRepository needs a non-empty constant reason.', 9],
            [self::FIXTURE . 'SweepService::run() declares #[CrossTenant], but ' . self::FIXTURE . 'SweepService is no repository.', 11],
        ]);
    }

    protected function getRule(): Rule
    {
        return new RepositoryTenantRule();
    }

    /**
     * @return list<string>
     */
    private static function files(string ...$classes): array
    {
        return array_values(array_map(static fn(string $class): string => __DIR__ . '/../../Fixture/PHPStan/' . $class . '.php', $classes));
    }

    private static function missing(string $method): string
    {
        return self::FIXTURE . $method . '() must take the tenant first, as Ulid $tenantId or an entity whose tenantId() returns it, or declare #[CrossTenant] with a reason.';
    }
}
