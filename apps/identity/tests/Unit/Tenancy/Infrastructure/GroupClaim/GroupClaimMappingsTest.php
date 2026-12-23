<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Unit\Tenancy\Infrastructure\GroupClaim;

use GardenManager\Identity\Tenancy\Infrastructure\GroupClaim\GroupClaimCheck;
use GardenManager\Identity\Tenancy\Infrastructure\GroupClaim\GroupClaimMappings;
use GardenManager\Identity\Tenancy\Infrastructure\GroupClaim\InvalidGroupClaimMappings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Ulid;

#[CoversClass(GroupClaimMappings::class)]
#[CoversClass(GroupClaimCheck::class)]
final class GroupClaimMappingsTest extends TestCase
{
    private const string NORTH = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
    private const string SOUTH = '01JF3Q7X8Y9Z0A1B2C3D4E5G3C';
    private const string PRUNERS = '01JF3Q7X8Y9Z0A1B2C3D4E5G4D';
    private const string WATERERS = '01JF3Q7X8Y9Z0A1B2C3D4E5G5E';

    public function testGivesTheGroupsOfTheValuesByTenantWithEveryTenantThatAMappingNames(): void
    {
        $mappings = $this->mappings([
            ['value' => 'plots-prune', 'tenant' => self::NORTH, 'group' => self::PRUNERS],
            ['value' => 'plots-all', 'tenant' => self::NORTH, 'group' => self::PRUNERS],
            ['value' => 'plots-all', 'tenant' => self::NORTH, 'group' => self::WATERERS],
            ['value' => '7', 'tenant' => self::SOUTH, 'group' => self::WATERERS],
        ]);

        self::assertSame([self::NORTH => [self::PRUNERS, self::WATERERS], self::SOUTH => []], self::ids($mappings, ['plots-all', 'unknown']));
        self::assertSame([self::NORTH => [], self::SOUTH => [self::WATERERS]], self::ids($mappings, ['7']));
        self::assertSame([self::NORTH => [], self::SOUTH => []], self::ids($mappings, ['Plots-All']), 'A value is compared as it is.');
        self::assertSame([], self::ids($this->mappings([]), ['plots-all']));
    }

    #[TestWith(['', 'is not JSON'])]
    #[TestWith(['{"value": "a"}', 'is not a JSON list'])]
    #[TestWith(['"a"', 'is not a JSON list'])]
    #[TestWith(['["a"]', 'Mapping 0 of GROUP_CLAIM_MAPPINGS does not have exactly the fields value, tenant, group'])]
    #[TestWith(['[{"value": "a", "tenant": "01ARZ3NDEKTSV4RRFFQ69G5FAV"}]', 'does not have exactly the fields'])]
    #[TestWith(['[{"value": "a", "tenant": "01ARZ3NDEKTSV4RRFFQ69G5FAV", "group": "01JF3Q7X8Y9Z0A1B2C3D4E5G4D", "role": "b"}]', 'does not have exactly the fields'])]
    #[TestWith(['[{"value": " a", "tenant": "01ARZ3NDEKTSV4RRFFQ69G5FAV", "group": "01JF3Q7X8Y9Z0A1B2C3D4E5G4D"}]', 'The value of mapping 0'])]
    #[TestWith(['[{"value": 7, "tenant": "01ARZ3NDEKTSV4RRFFQ69G5FAV", "group": "01JF3Q7X8Y9Z0A1B2C3D4E5G4D"}]', 'The value of mapping 0'])]
    #[TestWith(['[{"value": "a", "tenant": "north", "group": "01JF3Q7X8Y9Z0A1B2C3D4E5G4D"}]', 'The tenant of mapping 0'])]
    #[TestWith(['[{"value": "a", "tenant": "01ARZ3NDEKTSV4RRFFQ69G5FAV", "group": "01jf3q7x8y9z0a1b2c3d4e5g4d"}]', 'The group of mapping 0'])]
    public function testAnInvalidMappingFailsTheReadinessOnlyWhileTheClaimIsFollowed(string $json, string $message): void
    {
        new GroupClaimCheck(new GroupClaimMappings(false, 'groups', $json))->check();

        $this->expectException(InvalidGroupClaimMappings::class);
        $this->expectExceptionMessageIsOrContains($message);

        new GroupClaimCheck(new GroupClaimMappings(true, 'groups', $json))->check();
    }

    public function testAClaimWithoutANameIsInvalid(): void
    {
        $this->expectException(InvalidGroupClaimMappings::class);

        new GroupClaimMappings(true, ' ', '[]')->validate();
    }

    /**
     * @param list<array<string, string>> $mappings
     */
    private function mappings(array $mappings): GroupClaimMappings
    {
        return new GroupClaimMappings(true, 'groups', json_encode($mappings, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $values
     *
     * @return array<string, list<string>>
     */
    private static function ids(GroupClaimMappings $mappings, array $values): array
    {
        return array_map(static fn(array $groups): array => array_map(static fn(Ulid $group): string => (string) $group, $groups), $mappings->groupsOf($values));
    }
}
