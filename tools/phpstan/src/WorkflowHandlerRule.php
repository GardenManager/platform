<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Reports a signal, query or update handler that a workflow registers at runtime, whose types WorkflowPayloadRule does
 * not see, tests aside.
 *
 * @implements Rule<CallLike>
 */
final class WorkflowHandlerRule implements Rule
{
    private const array REGISTRATIONS = ['registersignal', 'registerquery', 'registerupdate', 'registerdynamicsignal', 'registerdynamicquery', 'registerdynamicupdate'];

    public function getNodeType(): string
    {
        return CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ((!$node instanceof StaticCall && !$node instanceof MethodCall) || !$node->name instanceof Identifier
            || !in_array($node->name->toLowerString(), self::REGISTRATIONS, true) || str_contains($scope->getNamespace() . '\\', '\Tests\\')) {
            return [];
        }
        $target = match (true) {
            $node instanceof MethodCall => $scope->getType($node->var),
            $node->class instanceof Name => $scope->resolveTypeByName($node->class),
            default => $scope->getType($node->class)->getObjectTypeOrClassStringObjectType(),
        };
        if (!array_any(['Temporal\Workflow', 'Temporal\Workflow\WorkflowContextInterface'], static fn(string $class): bool => new ObjectType($class)->isSuperTypeOf($target)->yes())) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf('%s() takes a handler whose types no rule checks. Declare a method with #[SignalMethod], #[QueryMethod] or #[UpdateMethod].', $node->name->toString()))
            ->identifier('workflowPayload.handler')->build()];
    }
}
