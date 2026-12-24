<?php

declare(strict_types=1);

namespace GardenManager\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Reports exit, die and dd(), which end the FrankenPHP worker of a request, everywhere but in the top-level code of a
 * script, such as bin/console. A file a request loads is no script.
 *
 * @implements Rule<Expr>
 */
final class WorkerExitRule implements Rule
{
    private const string LOADED_BY_REQUESTS = '~/(?:apps/[^/]+|packages/[^/]+|templates/service)/(?:config|migrations|public|src)/~';
    private const array FUNCTIONS = ['exit', 'die', 'dd'];

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        return match (true) {
            $node instanceof Exit_ => self::check(Exit_::KIND_DIE === $node->getAttribute('kind') ? 'die' : 'exit', $scope),
            $node instanceof FuncCall && $node->name instanceof Name => self::check($node->name->toLowerString(), $scope),
            default => [],
        };
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public static function check(string $function, Scope $scope): array
    {
        if (!in_array($function, self::FUNCTIONS, true) || self::isScriptCode($scope)) {
            return [];
        }

        return [RuleErrorBuilder::message(sprintf('%s() ends the worker of the request, which other requests share. Throw an exception or return.', $function))
            ->identifier('workerExit.exit')->build()];
    }

    private static function isScriptCode(Scope $scope): bool
    {
        return !$scope->isInClass()
            && null === $scope->getFunction()
            && !$scope->isInAnonymousFunction()
            && 1 !== preg_match(self::LOADED_BY_REQUESTS, $scope->getFile());
    }
}
