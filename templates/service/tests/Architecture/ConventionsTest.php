<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class ConventionsTest
{
    public function testCommandHandlersCannotPublishDirectlyToKafka(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::appliesAttribute(AsMessageHandler::class, arguments: ['bus' => 'command.bus']))
            ->shouldNot()->dependOn()->classes(Selector::inNamespace('RdKafka'));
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
