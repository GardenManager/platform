<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit\Problem;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use GardenManager\Platform\ApiClient\Problem\Violation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints;

/**
 * The codes are copies of the constants of Symfony Validator, a development dependency of this package only.
 */
#[CoversClass(ConstraintCode::class)]
#[CoversClass(Violation::class)]
final class ConstraintCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{ConstraintCode, string}>
     */
    public static function codes(): iterable
    {
        yield 'IsBlank' => [ConstraintCode::IsBlank, Constraints\NotBlank::IS_BLANK_ERROR];
        yield 'IsNull' => [ConstraintCode::IsNull, Constraints\NotNull::IS_NULL_ERROR];
        yield 'TooShort' => [ConstraintCode::TooShort, Constraints\Length::TOO_SHORT_ERROR];
        yield 'TooLong' => [ConstraintCode::TooLong, Constraints\Length::TOO_LONG_ERROR];
        yield 'WrongLength' => [ConstraintCode::WrongLength, Constraints\Length::NOT_EQUAL_LENGTH_ERROR];
        yield 'InvalidEmail' => [ConstraintCode::InvalidEmail, Constraints\Email::INVALID_FORMAT_ERROR];
        yield 'NoSuchChoice' => [ConstraintCode::NoSuchChoice, Constraints\Choice::NO_SUCH_CHOICE_ERROR];
        yield 'TooFewChoices' => [ConstraintCode::TooFewChoices, Constraints\Choice::TOO_FEW_ERROR];
        yield 'TooManyChoices' => [ConstraintCode::TooManyChoices, Constraints\Choice::TOO_MANY_ERROR];
        yield 'NotInRange' => [ConstraintCode::NotInRange, Constraints\Range::NOT_IN_RANGE_ERROR];
        yield 'AboveRange' => [ConstraintCode::AboveRange, Constraints\Range::TOO_HIGH_ERROR];
        yield 'BelowRange' => [ConstraintCode::BelowRange, Constraints\Range::TOO_LOW_ERROR];
        yield 'NotGreaterThan' => [ConstraintCode::NotGreaterThan, Constraints\GreaterThan::TOO_LOW_ERROR];
        yield 'NotGreaterThanOrEqual' => [ConstraintCode::NotGreaterThanOrEqual, Constraints\GreaterThanOrEqual::TOO_LOW_ERROR];
        yield 'NotLessThan' => [ConstraintCode::NotLessThan, Constraints\LessThan::TOO_HIGH_ERROR];
        yield 'NotLessThanOrEqual' => [ConstraintCode::NotLessThanOrEqual, Constraints\LessThanOrEqual::TOO_HIGH_ERROR];
        yield 'InvalidDateFormat' => [ConstraintCode::InvalidDateFormat, Constraints\Date::INVALID_FORMAT_ERROR];
        yield 'InvalidDate' => [ConstraintCode::InvalidDate, Constraints\Date::INVALID_DATE_ERROR];
        yield 'InvalidDateTimeFormat' => [ConstraintCode::InvalidDateTimeFormat, Constraints\DateTime::INVALID_FORMAT_ERROR];
        yield 'InvalidDateTime' => [ConstraintCode::InvalidDateTime, Constraints\DateTime::INVALID_DATE_ERROR];
        yield 'InvalidTime' => [ConstraintCode::InvalidTime, Constraints\DateTime::INVALID_TIME_ERROR];
        yield 'InvalidType' => [ConstraintCode::InvalidType, Constraints\Type::INVALID_TYPE_ERROR];
        yield 'NoRegexMatch' => [ConstraintCode::NoRegexMatch, Constraints\Regex::REGEX_FAILED_ERROR];
        yield 'InvalidUrl' => [ConstraintCode::InvalidUrl, Constraints\Url::INVALID_URL_ERROR];
    }

    #[DataProvider('codes')]
    public function testEveryCodeIsTheOneOfItsConstraint(ConstraintCode $code, string $constant): void
    {
        self::assertSame($constant, $code->value);
    }

    public function testEveryCodeIsChecked(): void
    {
        $checked = array_map(static fn(array $case): ConstraintCode => $case[0], iterator_to_array(self::codes(), false));

        self::assertSame(ConstraintCode::cases(), $checked);
    }

    public function testAViolationNamesTheConstraintOfItsCode(): void
    {
        self::assertSame(ConstraintCode::TooLong, new Violation('name', 'This value is too long.', Constraints\Length::TOO_LONG_ERROR)->constraintCode());
        self::assertNull(new Violation('name', 'This name is taken.', 'plant-name-taken')->constraintCode());
        self::assertNull(new Violation('name', 'Without a code.')->constraintCode());
    }
}
