<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class ConventionsTest
{
    public function testClassesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('GardenManager\Identity'),
                Selector::Not(Selector::isInterface()),
                Selector::Not(Selector::isAbstract()),
            ))
            ->should()->beFinal();
    }
}
