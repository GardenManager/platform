<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\Tests\Unit\PHPStan;

use GardenManager\Platform\Cqrs\PHPStan\MessageClassRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @extends RuleTestCase<MessageClassRule>
 */
#[CoversClass(MessageClassRule::class)]
final class MessageClassRuleTest extends RuleTestCase
{
    public function testReportsMessagesThatAreNotFinalReadonlyOrOfOneKind(): void
    {
        $fixture = 'GardenManager\Platform\Cqrs\Tests\Fixture\PHPStan\\';

        $this->analyse(array_map(static fn(string $class): string => __DIR__ . '/../../Fixture/PHPStan/' . $class . '.php', [
            'SealedCommand',
            'OpenQuery',
            'MutableCommand',
            'AmbiguousMessage',
            'TenantScopedCommand',
        ]), [
            [$fixture . 'OpenQuery must be a final readonly class.', 10],
            [$fixture . 'MutableCommand must be a final readonly class.', 10],
            [$fixture . 'AmbiguousMessage cannot be both a Command and a Query.', 11],
        ]);
    }

    protected function getRule(): Rule
    {
        return new MessageClassRule();
    }
}
