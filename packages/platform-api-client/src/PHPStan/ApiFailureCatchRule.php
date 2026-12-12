<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\PHPStan;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use PhpParser\Node;
use PhpParser\Node\Stmt\Catch_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * A catch that would catch an ApiException, by its class or by a wider one such as RuntimeException or Throwable,
 * belongs to a class or method marked #[HandlesApiFailures] with a constant, non-blank reason: the failures of service
 * API calls are presented by the error handling of the application, not by the code that made the call.
 *
 * @implements Rule<Catch_>
 */
final readonly class ApiFailureCatchRule implements Rule
{
    public function getNodeType(): string
    {
        return Catch_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $apiException = new ObjectType(ApiException::class);
        $caught = [];
        foreach ($node->types as $type) {
            $class = new ObjectType($scope->resolveName($type));
            if ($class->isSuperTypeOf($apiException)->yes() || $apiException->isSuperTypeOf($class)->yes()) {
                $caught[] = $class->getClassName();
            }
        }
        if ([] === $caught || $this->documented($scope)) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf(
            'A catch of %s catches the failures of service API calls, which the error handling of the application presents. Mark the class or method #[HandlesApiFailures] with a reason if it must handle them.',
            implode('|', $caught),
        ))->identifier('platformApiClient.apiFailureCatch')->build()];
    }

    private function documented(Scope $scope): bool
    {
        $class = $scope->getClassReflection()?->getNativeReflection();
        if (null === $class) {
            return false;
        }
        $attributes = $class->getAttributes(HandlesApiFailures::class);
        $method = $scope->getFunction()?->getName();
        if (null !== $method && $class->hasMethod($method)) {
            $attributes = [...$attributes, ...$class->getMethod($method)->getAttributes(HandlesApiFailures::class)];
        }
        foreach ($attributes as $attribute) {
            $arguments = $attribute->getArguments();
            $reason = $arguments['reason'] ?? $arguments[0] ?? null;
            if (is_string($reason) && '' !== trim($reason)) {
                return true;
            }
        }

        return false;
    }
}
