<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class ConventionsTest
{
    public function testClassesAreFinal(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('GardenManager\Web'),
                Selector::Not(Selector::isInterface()),
                Selector::Not(Selector::isAbstract()),
            ))
            ->should()->beFinal();
    }

    /**
     * nikic/php-parser is a development dependency, and the attribute route loader loads every class of src/ in
     * production too.
     */
    public function testNoClassExtendsOrImplementsAClassOfPhpParser(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('GardenManager\Web'))
            ->shouldNot()->extend()
            ->classes(Selector::inNamespace('PhpParser'));
    }

    public function testNoClassImplementsAnInterfaceOfPhpParser(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('GardenManager\Web'))
            ->shouldNot()->implement()
            ->classes(Selector::inNamespace('PhpParser'));
    }
}
