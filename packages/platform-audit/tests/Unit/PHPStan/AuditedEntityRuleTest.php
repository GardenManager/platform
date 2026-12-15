<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Unit\PHPStan;

use GardenManager\Platform\Audit\PHPStan\AuditedEntityRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @extends RuleTestCase<AuditedEntityRule>
 */
#[CoversClass(AuditedEntityRule::class)]
final class AuditedEntityRuleTest extends RuleTestCase
{
    private const string FIXTURE = 'GardenManager\Platform\Audit\Tests\Fixture\PHPStan\\';

    public function testAcceptsAnAuditedEntityWithItsMarksAndAnEntityThatSaysWhyItIsNotAudited(): void
    {
        $this->analyse(self::files('AuditedPlot', 'NotAuditedNote'), []);
    }

    public function testReportsAnEntityThatDeclaresNeither(): void
    {
        $this->analyse(self::files('UnmarkedEntity'), [
            ['The Doctrine entity ' . self::FIXTURE . 'UnmarkedEntity declares neither #[Audited] with its resource type nor #[NotAudited] with a reason.', 9],
        ]);
    }

    public function testReportsABlankReasonBothMarksAndAResourceTypeOfAnotherForm(): void
    {
        $this->analyse(self::files('BlankReasonEntity', 'BothMarksEntity', 'BadResourceTypeEntity'), [
            ['#[NotAudited] on ' . self::FIXTURE . 'BlankReasonEntity needs a non-empty constant reason.', 11],
            [self::FIXTURE . 'BothMarksEntity declares both #[Audited] and #[NotAudited].', 10],
            ['#[Audited] on ' . self::FIXTURE . 'BadResourceTypeEntity needs a constant resource type of the form <service>.<resource>.', 11],
        ]);
    }

    public function testReportsTheMarksOfAClassThatIsNoEntity(): void
    {
        $this->analyse(self::files('NotAnEntity'), [
            [self::FIXTURE . 'NotAnEntity is no Doctrine entity, so it declares neither #[Audited] nor #[NotAudited].', 9],
            [self::FIXTURE . 'NotAnEntity::$code is excluded or masked, but ' . self::FIXTURE . 'NotAnEntity is not audited.', 12],
        ]);
    }

    public function testReportsAPropertyBothExcludedAndMaskedAndOneThatMayHoldAnEmailAddress(): void
    {
        $this->analyse(self::files('MarkedTwiceEntity'), [
            [self::FIXTURE . 'MarkedTwiceEntity::$code is either excluded or masked, not both.', 15],
            [self::FIXTURE . 'MarkedTwiceEntity::$email may hold an email address, which no event carries: exclude or mask it.', 18],
        ]);
    }

    protected function getRule(): Rule
    {
        return new AuditedEntityRule();
    }

    /**
     * @return list<string>
     */
    private static function files(string ...$classes): array
    {
        return array_values(array_map(static fn(string $class): string => dirname(__DIR__, 2) . '/Fixture/PHPStan/' . $class . '.php', $classes));
    }
}
