<?php

declare(strict_types=1);

namespace Fixture\Demo\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class DomainTest
{
    public function testDomainClassesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('/^Fixture\\\\Demo\\\\[^\\\\]+\\\\Domain(\\\\|$)/', true),
                Selector::Not(Selector::isInterface()),
            ))
            ->should()->beFinal();
    }
}
