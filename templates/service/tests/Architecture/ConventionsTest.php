<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Architecture;

use GardenManager\Platform\Cqrs\PHPStan\CommandHandlerSelector;
use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class ConventionsTest
{
    public function testCommandHandlersCannotPublishDirectlyToKafka(): Rule
    {
        return PHPat::rule()
            ->classes(new CommandHandlerSelector())
            ->shouldNot()->dependOn()->classes(
                Selector::inNamespace('RdKafka'),
                Selector::inNamespace('GardenManager\Platform\Messaging\Relay'),
            );
    }

    public function testClassesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('GardenManager\Skeleton'),
                Selector::Not(Selector::isInterface()),
                Selector::Not(Selector::isAbstract()),
            ))
            ->should()->beFinal();
    }
}
