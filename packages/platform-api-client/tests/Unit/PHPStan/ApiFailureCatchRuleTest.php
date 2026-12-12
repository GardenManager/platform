<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Unit\PHPStan;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Platform\ApiClient\PHPStan\ApiFailureCatchRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Throwable;

/**
 * @extends RuleTestCase<ApiFailureCatchRule>
 */
#[CoversClass(ApiFailureCatchRule::class)]
final class ApiFailureCatchRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'A catch of %s catches the failures of service API calls, which the error handling of the application presents. Mark the class or method #[HandlesApiFailures] with a reason if it must handle them.';

    public function testReportsEveryCatchOfAnApiFailureOutsideADocumentedClassOrMethod(): void
    {
        $this->analyse(array_map(static fn(string $class): string => __DIR__ . '/../../Fixture/PHPStan/' . $class . '.php', [
            'UndocumentedCatch',
            'OtherCatches',
            'DocumentedMethod',
            'DocumentedClass',
        ]), [
            [sprintf(self::MESSAGE, ApiNotFound::class), 19],
            [sprintf(self::MESSAGE, RuntimeException::class), 27],
            [sprintf(self::MESSAGE, Throwable::class), 35],
            [sprintf(self::MESSAGE, ApiException::class), 43],
            [sprintf(self::MESSAGE, ApiException::class), 52],
            [sprintf(self::MESSAGE, ApiException::class), 40],
            [sprintf(self::MESSAGE, ApiException::class), 48],
        ]);
    }

    protected function getRule(): Rule
    {
        return new ApiFailureCatchRule();
    }
}
