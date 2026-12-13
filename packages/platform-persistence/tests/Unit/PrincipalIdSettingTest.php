<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Tests\Unit;

use GardenManager\Platform\Persistence\PrincipalIdSetting;
use GardenManager\Platform\Persistence\Tests\Fixture\FixedPrincipalId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PrincipalIdSetting::class)]
final class PrincipalIdSettingTest extends TestCase
{
    public function testThePrincipalOfTheSourceIsTheValue(): void
    {
        $principalId = Uuid::v4()->toRfc4122();
        $source = new FixedPrincipalId();
        $source->principalId = $principalId;

        $setting = new PrincipalIdSetting($source);

        self::assertSame('app.principal_id', $setting->name());
        self::assertSame($principalId, $setting->value());
    }

    public function testWithoutAPrincipalTheValueIsEmpty(): void
    {
        self::assertSame('', new PrincipalIdSetting(new FixedPrincipalId())->value());
        self::assertSame('', new PrincipalIdSetting()->value());
    }

    public function testTheValueIsReadAgainForEveryTransaction(): void
    {
        $source = new FixedPrincipalId();
        $setting = new PrincipalIdSetting($source);
        $first = Uuid::v4()->toRfc4122();
        $second = Uuid::v4()->toRfc4122();

        $source->principalId = $first;
        $values = [$setting->value()];
        $source->principalId = $second;
        $values[] = $setting->value();

        self::assertSame([$first, $second], $values);
    }
}
