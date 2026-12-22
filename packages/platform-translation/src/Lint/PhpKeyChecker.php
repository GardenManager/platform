<?php

declare(strict_types=1);

namespace GardenManager\Platform\Translation\Lint;

use GardenManager\PHPStan\WorkerState;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Checks that PHP code writes a translation key and its domain as literals: in a TranslatableMessage, in t() and in
 * a call of trans(), unless that call passes the translator, as TranslatableInterface::trans() does. It extends no
 * class of nikic/php-parser, a development dependency: the attribute route loader loads every class of src/ in
 * production too.
 */
#[WorkerState(reason: 'TranslationLinter creates one for each run of a console command.')]
final class PhpKeyChecker
{
    private const string T_FUNCTION = 'Symfony\Component\Translation\t';

    private string $file = '';

    /** @var list<Finding> */
    private array $findings = [];

    /**
     * Checks the PHP file at $path, named $file in the findings.
     */
    public function check(string $path, string $file): void
    {
        $this->file = $file;
        try {
            $statements = new ParserFactory()->createForHostVersion()->parse((string) file_get_contents($path)) ?? [];
        } catch (Error $error) {
            $this->findings[] = new Finding($file, $error->getStartLine() > 0 ? $error->getStartLine() : null, 'does not parse: ' . $error->getRawMessage());

            return;
        }
        $statements = new NodeTraverser(new NameResolver())->traverse($statements);
        foreach (new NodeFinder()->find($statements, static fn(Node $node): bool => true) as $node) {
            $this->node($node);
        }
    }

    /**
     * @return list<Finding>
     */
    public function findings(): array
    {
        return $this->findings;
    }

    private function node(Node $node): void
    {
        if ($node instanceof New_ && $node->class instanceof Name && TranslatableMessage::class === $node->class->toString()) {
            $this->literal($node, 'message', 'TranslatableMessage');
        } elseif ($node instanceof FuncCall && $node->name instanceof Name && self::T_FUNCTION === $node->name->toString()) {
            $this->literal($node, 'message', 't()');
        } elseif (($node instanceof MethodCall || $node instanceof NullsafeMethodCall) && $node->name instanceof Identifier && 'trans' === $node->name->toString() && !$node->isFirstClassCallable()) {
            $arguments = $node->getArgs();
            $key = self::argument($arguments, 'id', 0);
            if (null === $key || null !== self::argument($arguments, 'translator', -1) || self::isTranslator($key)) {
                return;
            }
            if (!$key instanceof String_) {
                $this->findings[] = new Finding($this->file, $node->getStartLine(), 'the key of trans() is not a literal: write the key as a string or pass a TranslatableMessage');
            }
            $domain = self::argument($arguments, 'domain', 2);
            if (null !== $domain && !$domain instanceof String_) {
                $this->findings[] = new Finding($this->file, $node->getStartLine(), 'the domain of trans() is not a literal: write the domain as a string');
            }
        }
    }

    private function literal(New_|FuncCall $node, string $message, string $what): void
    {
        if ($node->isFirstClassCallable()) {
            return;
        }
        $arguments = $node->getArgs();
        if (array_any($arguments, static fn(Arg $argument): bool => $argument->unpack)) {
            $this->findings[] = new Finding($this->file, $node->getStartLine(), sprintf('the arguments of %s are unpacked: write the key and the domain as literals', $what));

            return;
        }
        $key = self::argument($arguments, $message, 0);
        if (null !== $key && !$key instanceof String_) {
            $this->findings[] = new Finding($this->file, $node->getStartLine(), sprintf('the key of %s is not a literal: write the key as a string', $what));
        }
        $domain = self::argument($arguments, 'domain', 2);
        if (null !== $domain && !$domain instanceof String_) {
            $this->findings[] = new Finding($this->file, $node->getStartLine(), sprintf('the domain of %s is not a literal: write the domain as a string', $what));
        }
    }

    /**
     * Whether $argument is a translator by its name: $translator, $this->translator or getTranslator().
     */
    private static function isTranslator(Expr $argument): bool
    {
        $name = match (true) {
            $argument instanceof Variable => $argument->name,
            $argument instanceof PropertyFetch, $argument instanceof NullsafePropertyFetch, $argument instanceof MethodCall, $argument instanceof NullsafeMethodCall => $argument->name,
            default => null,
        };
        $name = $name instanceof Identifier ? $name->toString() : $name;

        return is_string($name) && 1 === preg_match('/translator$/i', $name);
    }

    /**
     * @param array<Arg> $arguments
     */
    private static function argument(array $arguments, string $name, int $position): ?Expr
    {
        foreach ($arguments as $argument) {
            if ($name === $argument->name?->toString()) {
                return $argument->value;
            }
        }
        $positional = array_values(array_filter($arguments, static fn(Arg $argument): bool => null === $argument->name));

        return isset($positional[$position]) ? $positional[$position]->value : null;
    }
}
