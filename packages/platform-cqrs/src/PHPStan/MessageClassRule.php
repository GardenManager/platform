<?php

declare(strict_types=1);

namespace GardenManager\Platform\Cqrs\PHPStan;

use GardenManager\Platform\Cqrs\Message\Command;
use GardenManager\Platform\Cqrs\Message\Query;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A command or query is a final readonly class and is not both.
 *
 * @implements Rule<InClassNode>
 */
final readonly class MessageClassRule implements Rule
{
    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        if ($class->isInterface()) {
            return [];
        }
        $command = $class->implementsInterface(Command::class);
        $query = $class->implementsInterface(Query::class);
        if (!$command && !$query) {
            return [];
        }
        $errors = [];
        if ($command && $query) {
            $errors[] = RuleErrorBuilder::message(sprintf('%s cannot be both a Command and a Query.', $class->getName()))
                ->identifier('platformCqrs.message.bothKinds')
                ->build();
        }
        if (!$class->isFinal() || !$class->isReadOnly()) {
            $errors[] = RuleErrorBuilder::message(sprintf('%s must be a final readonly class.', $class->getName()))
                ->identifier('platformCqrs.message.finalReadonly')
                ->build();
        }

        return $errors;
    }
}
