<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;

/**
 * Reports the callable array [$client, 'write'] of the clients of OpenFGA.
 *
 * @implements Rule<Array_>
 */
final class AuthorizationWriteArrayRule implements Rule
{
    public function getNodeType(): string
    {
        return Array_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $items = array_values($node->items);
        if (2 !== count($items)) {
            return [];
        }
        [$target, $method] = $items;
        if (null !== $target->key || null !== $method->key || $target->unpack || $method->unpack) {
            return [];
        }

        return AuthorizationWriteRule::check($method->value, $target->value, $scope);
    }
}
