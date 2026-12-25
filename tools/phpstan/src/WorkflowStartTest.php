<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * The architecture test of every project that lets only the starter of platform-temporal start a workflow: other code
 * asks for one with WorkflowStarts, in the transaction of its command.
 */
final class WorkflowStartTest
{
    public function testOnlyTheStarterCallsTemporal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('GardenManager'),
                Selector::Not(Selector::inNamespace('GardenManager\Platform\Temporal')),
                Selector::Not(Selector::inNamespace('/^GardenManager\\\\(.+\\\\)?Tests(\\\\|$)/', true)),
            ))
            ->shouldNot()->dependOn()->classes(
                Selector::inNamespace('Temporal\Client'),
                Selector::inNamespace('GardenManager\Platform\Temporal\Starter'),
            )
            ->because('a command asks for a workflow with WorkflowStarts, in its own transaction');
    }
}
