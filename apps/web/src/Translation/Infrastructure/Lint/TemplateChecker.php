<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Lint;

use Symfony\Bridge\Twig\Node\TransNode;
use Symfony\UX\TwigComponent\Twig\ComponentNode;
use Symfony\UX\TwigComponent\Twig\PropsNode;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Node\BlockNode;
use Twig\Node\BlockReferenceNode;
use Twig\Node\EmbedNode;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\Binary\ConcatBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\MethodCallExpression;
use Twig\Node\Expression\NameExpression;
use Twig\Node\Expression\OperatorEscapeInterface;
use Twig\Node\Expression\TempNameExpression;
use Twig\Node\ForNode;
use Twig\Node\MacroNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\PrintNode;
use Twig\Node\SetNode;
use Twig\Node\TextNode;
use Twig\Source;
use Twig\TwigFilter;

/**
 * Checks templates as the Twig environment of the app parses them: the text a user reads comes from a translation,
 * a translation key is a literal, and a deliberate exception carries {# i18n-ignore-next-line: <reason> #} on the
 * line before it. Text is a literal with a letter in the markup, in a visible attribute or bound to a name that holds
 * a text, and anywhere in Twig code a literal that reads like text (see readsLikeText()). Collects the literal keys
 * with the domain Twig gives them.
 */
final class TemplateChecker
{
    /** Names of variables, props and hash keys that hold a text a user reads. */
    private const string TEXT_NAME = '/(?:^|_)(?:label|title|description|placeholder|tooltip|message|text|heading|caption)$|[a-z0-9](?:Label|Title|Description|Placeholder|Tooltip|Message|Text|Heading|Caption)$/D';

    private const string IGNORE_MARKER = '/\{#-?\s*i18n-ignore-next-line\b(.*?)-?#\}/s';

    private string $file = '';

    /** @var array<string, array{int, string}> by line and text */
    private array $hardCoded = [];

    /** @var array<string, true> the names the template binds to a string, which are no translatable object */
    private array $boundToText = [];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var list<Finding> */
    private array $found = [];

    /** @var list<KeyUse> */
    private array $uses = [];

    /** @var array<string, BlockNode> */
    private array $blocks = [];

    /** @var array<array-key, ModuleNode> */
    private array $embedded = [];

    /** @var array<string, true> */
    private array $visited = [];

    public function __construct(
        private readonly Environment $twig,
    ) {}

    /**
     * Checks the template at $path, named $file in the findings.
     */
    public function check(string $path, string $file): void
    {
        $this->file = $file;
        $this->hardCoded = [];
        $this->found = [];
        $source = (string) file_get_contents($path);
        try {
            $module = $this->twig->parse($this->twig->tokenize(new Source(self::withComponentTagsOnOneLine($source), $file, $path)));
        } catch (Error $error) {
            $this->findings[] = new Finding($file, $error->getTemplateLine() > 0 ? $error->getTemplateLine() : null, 'does not parse: ' . $error->getRawMessage());

            return;
        }
        $this->boundToText = self::namesBoundToText($module);
        $this->module($module);
        $this->ignoreMarkedLines($source);
        usort($this->found, static fn(Finding $a, Finding $b): int => $a->line <=> $b->line);
        $this->findings = [...$this->findings, ...$this->found];
    }

    /**
     * @return list<Finding>
     */
    public function findings(): array
    {
        return $this->findings;
    }

    /**
     * @return list<KeyUse>
     */
    public function uses(): array
    {
        return $this->uses;
    }

    /**
     * Moves the line breaks inside each <twig:…> tag into a Twig comment right after it: the pre-lexer of Twig
     * components writes a tag on one line, which shifts the line numbers of everything below it. A finding in a tag
     * then names the line where the tag starts.
     */
    private static function withComponentTagsOnOneLine(string $source): string
    {
        $result = '';
        $length = strlen($source);
        $position = 0;
        while ($position < $length) {
            $end = self::twigCodeEnd($source, $position);
            if (null === $end && 0 === substr_compare($source, '<twig:', $position, 6)) {
                [$end, $tag] = self::componentTag($source, $position);
                $breaks = substr_count($tag, "\n");
                $result .= str_replace("\n", ' ', $tag) . ($breaks > 0 ? '{#' . str_repeat("\n", $breaks) . '#}' : '');
            } else {
                $end ??= $position + 1;
                $result .= substr($source, $position, $end - $position);
            }
            $position = $end;
        }

        return $result;
    }

    /**
     * The end of the Twig comment, expression or tag that starts at $position, if one does.
     */
    private static function twigCodeEnd(string $source, int $position): ?int
    {
        return match (substr($source, $position, 2)) {
            '{#' => false === ($end = strpos($source, '#}', $position + 2)) ? strlen($source) : $end + 2,
            '{{' => self::closingEnd($source, $position + 2, '}}'),
            '{%' => self::closingEnd($source, $position + 2, '%}'),
            default => null,
        };
    }

    /**
     * The end of $closer from $position on, outside the string literals of the Twig code.
     */
    private static function closingEnd(string $source, int $position, string $closer): int
    {
        $length = strlen($source);
        while ($position < $length) {
            $char = $source[$position];
            if ("'" === $char || '"' === $char) {
                $position = self::stringEnd($source, $position);

                continue;
            }
            if (0 === substr_compare($source, $closer, $position, 2)) {
                return $position + 2;
            }
            ++$position;
        }

        return $length;
    }

    private static function stringEnd(string $source, int $position): int
    {
        $quote = $source[$position];
        $length = strlen($source);
        for (++$position; $position < $length; ++$position) {
            if ('\\' === $source[$position]) {
                ++$position;
            } elseif ($quote === $source[$position]) {
                return $position + 1;
            }
        }

        return $length;
    }

    /**
     * The end of the <twig:…> tag that starts at $position, the > outside quoted values and Twig code, and the tag
     * without the # comments the pre-lexer allows between attributes, which end at a line break.
     *
     * @return array{int, string}
     */
    private static function componentTag(string $source, int $position): array
    {
        $length = strlen($source);
        $start = $position;
        $tag = '';
        $position += 6;
        while ($position < $length) {
            $char = $source[$position];
            if ('"' === $char || "'" === $char) {
                $end = strpos($source, $char, $position + 1);
                $end = false === $end ? $length : $end + 1;
            } elseif ('>' === $char) {
                $end = $position + 1;
            } elseif ('#' === $char && ctype_space($source[$position - 1])) {
                $end = strpos($source, "\n", $position);
                $end = false === $end ? $length : $end;
                $tag .= str_repeat(' ', $end - $position);
                $position = $end;

                continue;
            } else {
                $end = self::twigCodeEnd($source, $position) ?? $position + 1;
            }
            $tag .= substr($source, $position, $end - $position);
            $position = $end;
            if ('>' === $char) {
                break;
            }
        }

        return [$position, substr($source, $start, 6) . $tag];
    }

    private function module(ModuleNode $module): void
    {
        $outer = [$this->blocks, $this->embedded, $this->visited];
        $this->blocks = [];
        foreach ($module->getNode('blocks') as $blocks) {
            foreach ($blocks instanceof BlockNode ? [$blocks] : $blocks as $block) {
                if ($block instanceof BlockNode) {
                    $this->blocks[self::text($block, 'name')] = $block;
                }
            }
        }
        $this->embedded = [];
        $embedded = $module->getAttribute('embedded_templates');
        foreach ($embedded instanceof Node ? $embedded : [] as $template) {
            if ($template instanceof ModuleNode) {
                $this->embedded[self::arrayKey($template->getAttribute('index'))] = $template;
            }
        }
        $this->visited = [];

        $this->markup($module->getNode('body'));
        foreach (array_keys($this->blocks) as $name) {
            if (!isset($this->visited[$name])) {
                $this->visited[$name] = true;
                $this->markup($this->blocks[$name]->getNode('body'));
            }
        }
        $this->markup($module->getNode('macros'));

        [$this->blocks, $this->embedded, $this->visited] = $outer;
    }

    /**
     * Reads $node as markup that starts outside any HTML tag.
     */
    private function markup(Node $node): void
    {
        $markup = new Markup();
        $this->statement($node, $markup);
        foreach ($markup->found() as [$line, $description]) {
            $this->hardCoded[$line . "\n" . $description] ??= [$line, $description];
        }
    }

    private function statement(Node $node, Markup $markup): void
    {
        if ($node instanceof TextNode) {
            $markup->text(self::text($node, 'data'), $node->getTemplateLine());
        } elseif ($node instanceof PrintNode) {
            $expression = $node->getNode('expr');
            if ($markup->hole()) {
                $this->literals($expression, 'hard-coded text "%s"');
            }
            $this->expression($expression);
        } elseif ($node instanceof BlockReferenceNode) {
            $name = self::text($node, 'name');
            if (isset($this->blocks[$name]) && !isset($this->visited[$name])) {
                $this->visited[$name] = true;
                $this->statement($this->blocks[$name]->getNode('body'), $markup);
            }
        } elseif (null !== $index = self::embeddedIndex($node)) {
            $markup->hole();
            foreach (['props', 'variables'] as $variables) {
                if ($node->hasNode($variables)) {
                    $this->expression($node->getNode($variables));
                }
            }
            if (isset($this->embedded[$index])) {
                $this->module($this->embedded[$index]);
            }
        } elseif ($node instanceof TransNode) {
            $this->found[] = new Finding($this->file, $node->getTemplateLine(), 'the trans tag translates its content as a message: use the trans filter with a key');
        } elseif ($node instanceof SetNode) {
            $this->set($node);
        } elseif ($node instanceof PropsNode) { // @phpstan-ignore instanceof.internalClass (the nodes of Twig components have no public API)
            foreach ((array) $node->getAttribute('names') as $name) {
                if (is_string($name) && $node->hasNode($name)) {
                    $this->assignment($name, $node->getNode($name));
                }
            }
        } elseif ($node instanceof MacroNode) {
            foreach (array_chunk(array_values(iterator_to_array($node->getNode('arguments'))), 2) as $argument) {
                if (isset($argument[1])) {
                    $this->assignment(self::text($argument[0], 'name'), $argument[1]);
                }
            }
            $this->statement($node->getNode('body'), $markup);
        } elseif ($node instanceof AbstractExpression) {
            $this->expression($node);
        } else {
            foreach ($node as $child) {
                $this->statement($child, $markup);
            }
        }
    }

    private function set(SetNode $node): void
    {
        if (true === $node->getAttribute('capture')) {
            $this->markup($node->getNode('values'));

            return;
        }
        $names = [];
        foreach ($node->getNode('names') as $name) {
            $names[] = self::text($name, 'name');
        }
        $values = $node->getNode('values');
        foreach ($values instanceof AbstractExpression ? [$values] : array_values(iterator_to_array($values)) as $index => $value) {
            $this->assignment($names[$index] ?? '', $value);
        }
    }

    private function assignment(string $name, Node $value): void
    {
        if (1 === preg_match(self::TEXT_NAME, $name)) {
            $this->literals($value, sprintf('hard-coded text in %s: "%%s"', $name));
        }
        $this->expression($value);
    }

    private function expression(Node $node): void
    {
        if ($node instanceof ConstantExpression) {
            $value = $node->getAttribute('value');
            if (is_string($value) && self::readsLikeText($value)) {
                $this->hardCoded($node->getTemplateLine(), $value, sprintf('hard-coded text "%s"', Markup::excerpt($value)));
            }

            return;
        }
        $children = iterator_to_array($node);
        if ($node instanceof FilterExpression && in_array(self::filterName($node), ['trans', 'trans_html'], true)) {
            $arguments = $node->getNode('arguments');
            $domain = self::argument($arguments, 'domain', 'trans_html' === self::filterName($node) ? 2 : 1);
            $message = $node->getNode('node');
            $this->translated($message, $domain, $node->getTemplateLine());
            $children = array_filter(iterator_to_array($arguments), static fn(Node $argument): bool => $argument !== $domain);
            if (!$message instanceof ConstantExpression) {
                $children[] = $message;
            }
        } elseif ($node instanceof FunctionExpression && 't' === $node->getAttribute('name')) {
            $arguments = $node->getNode('arguments');
            $key = self::argument($arguments, 'message', 0);
            $domain = self::argument($arguments, 'domain', 2);
            if ($key instanceof ConstantExpression && is_string($key->getAttribute('value'))) {
                $this->translated($key, $domain, $node->getTemplateLine());
            } else {
                $this->found[] = new Finding($this->file, $node->getTemplateLine(), 'the key of t() is not a literal: write the key as a string');
            }
            $children = array_filter(iterator_to_array($arguments), static fn(Node $child): bool => $child !== $key && $child !== $domain);
        } elseif ($node instanceof ArrayExpression) {
            $children = [];
            foreach (array_chunk(array_values(iterator_to_array($node)), 2) as $pair) {
                $name = $pair[0] instanceof ConstantExpression ? $pair[0]->getAttribute('value') : null;
                if (isset($pair[1]) && is_string($name) && (1 === preg_match(Markup::VISIBLE_ATTRIBUTES, $name) || 1 === preg_match(self::TEXT_NAME, $name))) {
                    $this->literals($pair[1], sprintf('hard-coded text in %s: "%%s"', $name));
                }
                $children = [...$children, ...($pair[0] instanceof ConstantExpression ? [] : [$pair[0]]), ...array_slice($pair, 1)];
            }
        } elseif ($node instanceof GetAttrExpression) {
            $children = array_filter([$node->getNode('node'), $node->hasNode('arguments') ? $node->getNode('arguments') : null]);
        }
        foreach ($children as $child) {
            $this->expression($child);
        }
    }

    /**
     * A message translated in $domain: a literal key, or a translatable object from a variable, an attribute or a call.
     */
    private function translated(Node $message, ?Node $domain, int $line): void
    {
        if (null !== $domain && !($domain instanceof ConstantExpression && is_string($domain->getAttribute('value')))) {
            $this->found[] = new Finding($this->file, $line, 'the domain of a translation is not a literal: write the domain as a string');

            return;
        }
        if ($message instanceof ConstantExpression && is_string($key = $message->getAttribute('value'))) {
            $this->uses[] = new KeyUse(null === $domain ? 'messages' : self::text($domain, 'value'), $key, $this->file, $line);
        } elseif ($message instanceof NameExpression || $message instanceof TempNameExpression) {
            if (isset($this->boundToText[self::text($message, 'name')])) {
                $this->found[] = new Finding($this->file, $line, sprintf('the translation key is the string the template binds to %s: write the key as a literal or pass a translatable object', self::text($message, 'name')));
            }
        } elseif (!$message instanceof GetAttrExpression && !$message instanceof MethodCallExpression && !$message instanceof FunctionExpression) {
            $this->found[] = new Finding($this->file, $line, 'the translation key is built at runtime: write the key as a literal or pass a translatable object');
        }
    }

    /**
     * Records the literals with a letter that $node writes, described by $description.
     */
    private function literals(Node $node, string $description): void
    {
        foreach (self::constants($node) as $literal) {
            $value = self::text($literal, 'value');
            $this->hardCoded($literal->getTemplateLine(), $value, sprintf($description, Markup::excerpt($value)));
        }
    }

    /**
     * Records the literal $text at $line once, with the description of the first rule that finds it.
     */
    private function hardCoded(int $line, string $text, string $description): void
    {
        $this->hardCoded[$line . "\n" . $text] ??= [$line, $description];
    }

    /**
     * Whether a literal of Twig code reads like a text: a word that starts with a capital letter followed by a small
     * one, or words whose last one ends a sentence with a full stop, a question mark or an ellipsis. Identifiers,
     * paths, routes, CSS classes and date formats do not.
     */
    private static function readsLikeText(string $literal): bool
    {
        $literal = trim($literal);
        if (1 === preg_match('/^[\p{L}\p{N}_]+[.!?…]?$/u', $literal)) {
            return 1 === preg_match('/^\p{Lu}\p{Ll}/u', $literal);
        }
        if (1 !== preg_match('/\s/u', $literal)) {
            return false;
        }

        return 1 === preg_match('/(?:^|\s)\p{Lu}\p{Ll}|(?:^|\s)\p{L}+[.?…]$/u', $literal);
    }

    /**
     * The names that a set tag binds to anything but a variable, an attribute or a call, which can hold a translatable
     * object, and the targets of a for loop over a literal list, in the template and the templates it embeds.
     *
     * @return array<string, true>
     */
    private static function namesBoundToText(Node $node): array
    {
        $names = [];
        if ($node instanceof SetNode) {
            $values = $node->getNode('values');
            $values = $values instanceof AbstractExpression ? [$values] : array_values(iterator_to_array($values));
            foreach (array_values(iterator_to_array($node->getNode('names'))) as $index => $name) {
                $value = $values[$index] ?? null;
                if (true === $node->getAttribute('capture') || !($value instanceof NameExpression || $value instanceof TempNameExpression || $value instanceof GetAttrExpression || $value instanceof MethodCallExpression || $value instanceof FunctionExpression)) {
                    $names[self::text($name, 'name')] = true;
                }
            }
        } elseif ($node instanceof ForNode && $node->getNode('seq') instanceof ArrayExpression) {
            $names[self::text($node->getNode('value_target'), 'name')] = true;
        }
        foreach ($node as $child) {
            $names += self::namesBoundToText($child);
        }
        $embedded = $node instanceof ModuleNode ? $node->getAttribute('embedded_templates') : null;
        foreach ($embedded instanceof Node ? $embedded : [] as $template) {
            $names += self::namesBoundToText($template);
        }

        return $names;
    }

    /**
     * The string literals with a letter that $node writes as they are.
     *
     * @return list<ConstantExpression>
     */
    private static function constants(Node $node): array
    {
        if ($node instanceof ConstantExpression) {
            $value = $node->getAttribute('value');

            return is_string($value) && Markup::hasLetter($value) ? [$node] : [];
        }
        $operands = [];
        if ($node instanceof ConcatBinary) {
            $operands = [$node->getNode('left'), $node->getNode('right')];
        } elseif ($node instanceof OperatorEscapeInterface) {
            foreach ($node->getOperandNamesToEscape() as $operand) {
                $operands[] = $node->getNode($operand);
            }
        } elseif ($node instanceof FilterExpression && !in_array(self::filterName($node), ['trans', 'trans_html'], true)) {
            $operands[] = $node->getNode('node');
            if ('default' === self::filterName($node) && null !== $fallback = self::argument($node->getNode('arguments'), 'default', 0)) {
                $operands[] = $fallback;
            }
        }
        $constants = [];
        foreach ($operands as $operand) {
            $constants = [...$constants, ...self::constants($operand)];
        }

        return $constants;
    }

    private static function filterName(FilterExpression $node): string
    {
        $filter = $node->hasAttribute('twig_callable') ? $node->getAttribute('twig_callable') : null;
        if ($filter instanceof TwigFilter) {
            return $filter->getName();
        }

        return $node->hasNode('filter') ? self::text($node->getNode('filter'), 'value') : '';
    }

    /**
     * The index of the template a component or an embed tag embeds, or null for any other node.
     */
    private static function embeddedIndex(Node $node): int|string|null
    {
        if ($node instanceof EmbedNode) {
            return self::arrayKey($node->getAttribute('index'));
        }

        return $node instanceof ComponentNode ? self::arrayKey($node->getAttribute('embedded_index')) : null; // @phpstan-ignore instanceof.internalClass (the nodes of Twig components have no public API)
    }

    /**
     * The attribute $name of $node when it is a string, or an empty string.
     */
    private static function text(Node $node, string $name): string
    {
        $value = $node->hasAttribute($name) ? $node->getAttribute($name) : null;

        return is_string($value) ? $value : '';
    }

    private static function argument(Node $arguments, string $name, int $index): ?Node
    {
        if ($arguments->hasNode($name)) {
            return $arguments->getNode($name);
        }

        return $arguments->hasNode((string) $index) ? $arguments->getNode((string) $index) : null;
    }

    private static function arrayKey(mixed $value): int|string
    {
        return is_int($value) || is_string($value) ? $value : '';
    }

    /**
     * Turns the hard-coded text into findings, but on a line after a marker with a reason.
     */
    private function ignoreMarkedLines(string $source): void
    {
        $ignored = [];
        preg_match_all(self::IGNORE_MARKER, $source, $markers, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($markers as $marker) {
            $line = 1 + substr_count($source, "\n", 0, $marker[0][1] + strlen($marker[0][0]));
            if (1 === preg_match('/^\s*:\s*\S/', $marker[1][0])) {
                $ignored[$line + 1] = $line;
            } else {
                $this->found[] = new Finding($this->file, $line, 'the marker needs a reason: {# i18n-ignore-next-line: <reason> #}');
            }
        }
        $used = [];
        foreach ($this->hardCoded as [$line, $description]) {
            if (isset($ignored[$line])) {
                $used[$line] = true;
            } else {
                $this->found[] = new Finding($this->file, $line, $description);
            }
        }
        foreach ($ignored as $line => $markerLine) {
            if (!isset($used[$line])) {
                $this->found[] = new Finding($this->file, $markerLine, 'the marker ignores nothing: the next line has no hard-coded text');
            }
        }
    }
}
