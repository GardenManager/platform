<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\PHPStan;

use GardenManager\Platform\Cqrs\PHPStan\MessageHandlerRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @extends RuleTestCase<MessageHandlerRule>
 */
#[CoversClass(MessageHandlerRule::class)]
final class MessageHandlerRuleTest extends RuleTestCase
{
    public function testReportsAHandlerClassOrHandlerMethodInAClassThatIsNotFinal(): void
    {
        $this->analyse(array_map(static fn(string $class): string => __DIR__ . '/../../Fixture/PHPStan/' . $class . '.php', [
            'SealedHandler',
            'OpenHandler',
            'PlainService',
            'MethodLevelHandler',
        ]), [
            ['The message handler GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\OpenHandler must be final.', 9],
            ['The message handler GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\MethodLevelHandler must be final.', 9],
        ]);
    }

    protected function getRule(): Rule
    {
        return new MessageHandlerRule();
    }
}
