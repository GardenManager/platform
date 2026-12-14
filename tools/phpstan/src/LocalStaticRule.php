<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\Static_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<Static_>
 */
final class LocalStaticRule implements Rule
{
    public function getNodeType(): string
    {
        return Static_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $scope->getClassReflection();
        if (null === $class || !ServiceClass::matches($class) || ServiceClass::hasExemption($class)) {
            return [];
        }

        return [RuleErrorBuilder::message('A local static survives reset(). Remove it or declare #[WorkerState] with a reason.')
            ->identifier('workerState.localStatic')->build()];
    }
}
