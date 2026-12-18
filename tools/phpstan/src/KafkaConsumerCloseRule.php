<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use RdKafka\KafkaConsumer;

/**
 * Reports KafkaConsumer::close(), which leaves the threads of librdkafka running until PHP unloads the extension.
 *
 * @implements Rule<MethodCall>
 */
final class KafkaConsumerCloseRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return $node->isFirstClassCallable() ? [] : self::check($node->name, $node->var, $scope);
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public static function check(Expr|Identifier $name, Expr $target, Scope $scope): array
    {
        $names = $name instanceof Identifier ? [$name->toString()] : array_map(static fn($string): string => $string->getValue(), $scope->getType($name)->getConstantStrings());
        if ([] === array_filter($names, static fn(string $method): bool => 'close' === strtolower($method))) {
            return [];
        }
        if (!new ObjectType(KafkaConsumer::class)->isSuperTypeOf($scope->getType($target))->yes()) {
            return [];
        }

        return [RuleErrorBuilder::message('KafkaConsumer::close() leaves the threads of librdkafka running until they crash at the exit. Release the last reference to the consumer instead, which closes and destroys it.')
            ->identifier('rdkafka.consumerClose')->build()];
    }
}
