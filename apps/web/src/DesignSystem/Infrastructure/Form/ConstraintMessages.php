<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Form;

use GardenManager\Platform\ApiClient\Problem\ConstraintCode;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The text web shows for the violation of a Symfony Validator constraint, a key of the domain common.
 */
final class ConstraintMessages
{
    public static function of(ConstraintCode $code): TranslatableMessage
    {
        return match ($code) {
            ConstraintCode::IsBlank, ConstraintCode::IsNull => new TranslatableMessage('validation.required', domain: 'common'),
            ConstraintCode::TooShort => new TranslatableMessage('validation.too_short', domain: 'common'),
            ConstraintCode::TooLong => new TranslatableMessage('validation.too_long', domain: 'common'),
            ConstraintCode::WrongLength => new TranslatableMessage('validation.length', domain: 'common'),
            ConstraintCode::InvalidEmail => new TranslatableMessage('validation.email', domain: 'common'),
            ConstraintCode::NoSuchChoice => new TranslatableMessage('validation.choice', domain: 'common'),
            ConstraintCode::TooFewChoices, ConstraintCode::TooManyChoices => new TranslatableMessage('validation.choice_count', domain: 'common'),
            ConstraintCode::NotInRange => new TranslatableMessage('validation.out_of_range', domain: 'common'),
            ConstraintCode::AboveRange, ConstraintCode::NotLessThan, ConstraintCode::NotLessThanOrEqual => new TranslatableMessage('validation.too_high', domain: 'common'),
            ConstraintCode::BelowRange, ConstraintCode::NotGreaterThan, ConstraintCode::NotGreaterThanOrEqual => new TranslatableMessage('validation.too_low', domain: 'common'),
            ConstraintCode::InvalidDateFormat, ConstraintCode::InvalidDate, ConstraintCode::InvalidDateTimeFormat, ConstraintCode::InvalidDateTime => new TranslatableMessage('validation.date', domain: 'common'),
            ConstraintCode::InvalidTime => new TranslatableMessage('validation.time', domain: 'common'),
            ConstraintCode::InvalidUrl => new TranslatableMessage('validation.url', domain: 'common'),
            ConstraintCode::InvalidType, ConstraintCode::NoRegexMatch => new TranslatableMessage('validation.invalid', domain: 'common'),
        };
    }
}
