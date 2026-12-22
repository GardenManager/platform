<?php

declare(strict_types=1);

namespace GardenManager\Platform\Translation\Lint;

use GardenManager\PHPStan\WorkerState;

/**
 * Reads the HTML of a template piece by piece, the Twig code between the pieces as holes, and finds the text a user
 * reads in it: text nodes, the values of the attributes of VISIBLE_ATTRIBUTES and the value of an input that shows
 * it. The content of script and style elements and of HTML comments is no such text.
 */
#[WorkerState(reason: 'TranslationLinter creates one for each run of a console command.')]
final class Markup
{
    /**
     * Attributes a user reads or a screen reader announces: the confirmation of Turbo, and the Stimulus params and
     * values whose name ends in a word for a text, which a controller shows.
     */
    public const string VISIBLE_ATTRIBUTES = '/^(?:title|alt|placeholder|label|tooltip|aria-(?:label|description|roledescription|placeholder|valuetext|braillelabel|brailleroledescription)|data-turbo-confirm|data-[\w-]+-(?:title|description|label|message|text|placeholder|tooltip|heading|caption)-(?:param|value))$/i';

    /** The types of an input that does not show its value. */
    private const array VALUELESS_INPUT_TYPES = ['hidden', 'checkbox', 'radio', 'color', 'range', 'file', 'image'];

    private const int TEXT = 0;

    private const int TAG_NAME = 1;

    private const int END_TAG = 2;

    private const int TAG = 3;

    private const int ATTRIBUTE_NAME = 4;

    private const int AFTER_ATTRIBUTE_NAME = 5;

    private const int BEFORE_VALUE = 6;

    private const int VALUE = 7;

    private const int COMMENT = 8;

    private const int DECLARATION = 9;

    private const int RAW_TEXT = 10;

    private const array RAW_TEXT_ELEMENTS = ['script', 'style'];

    private int $state = self::TEXT;

    private int $line = 1;

    private string $tag = '';

    private string $attribute = '';

    private string $quote = '';

    private string $value = '';

    private int $valueLine = 0;

    private bool $valueHasHole = false;

    /** @var array{int, string}|null */
    private ?array $inputValue = null;

    private ?string $inputType = null;

    private string $text = '';

    private int $textLine = 0;

    private string $recent = '';

    /** @var list<array{int, string}> */
    private array $found = [];

    /**
     * Reads a piece of HTML that starts at $line.
     */
    public function text(string $html, int $line): void
    {
        $this->line = $line;
        $length = strlen($html);
        for ($position = 0; $position < $length; ++$position) {
            $this->read($html[$position], substr($html, $position + 1, 3));
            if ("\n" === $html[$position]) {
                ++$this->line;
            }
        }
    }

    /**
     * Skips Twig code that writes something at this point, and tells whether a user reads what it writes.
     */
    public function hole(): bool
    {
        switch ($this->state) {
            case self::TEXT:
                $this->endText();

                return true;
            case self::TAG_NAME:
                $this->state = self::TAG;

                return false;
            case self::ATTRIBUTE_NAME:
                $this->attribute .= '{}';

                return false;
            case self::BEFORE_VALUE:
                $this->quote = '';
                $this->value = '';
                $this->valueLine = $this->line;
                $this->state = self::VALUE;
                $this->valueHasHole = true;

                return $this->isVisible($this->attribute);
            case self::VALUE:
                $this->valueHasHole = true;

                return $this->isVisible($this->attribute);
            default:
                return false;
        }
    }

    /**
     * The text found since the last call, as lines and descriptions.
     *
     * @return list<array{int, string}>
     */
    public function found(): array
    {
        $this->endText();
        $found = $this->found;
        $this->found = [];

        return $found;
    }

    /**
     * Whether $text holds a letter once its character references are decoded.
     */
    public static function hasLetter(string $text): bool
    {
        return 1 === preg_match('/\p{L}/u', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * $text on one line, shortened to the start of it.
     */
    public static function excerpt(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > 60 ? mb_substr($text, 0, 59) . '…' : $text;
    }

    private function read(string $char, string $next): void
    {
        $space = ctype_space($char);
        switch ($this->state) {
            case self::TEXT:
                if ('<' === $char && $this->startsMarkup($next)) {
                    return;
                }
                if ('' === $this->text || ctype_space($this->text)) {
                    $this->textLine = $this->line;
                }
                $this->text .= $char;

                return;
            case self::TAG_NAME:
                if ($space || '/' === $char) {
                    $this->state = self::TAG;
                } elseif ('>' === $char) {
                    $this->endTag();
                } else {
                    $this->tag .= strtolower($char);
                }

                return;
            case self::END_TAG:
                if ('>' === $char) {
                    $this->state = self::TEXT;
                }

                return;
            case self::TAG:
            case self::AFTER_ATTRIBUTE_NAME:
                if ('>' === $char) {
                    $this->endTag();
                } elseif ('=' === $char && self::AFTER_ATTRIBUTE_NAME === $this->state) {
                    $this->state = self::BEFORE_VALUE;
                } elseif ('/' === $char) {
                    $this->state = self::TAG;
                } elseif (!$space) {
                    $this->attribute = $char;
                    $this->state = self::ATTRIBUTE_NAME;
                }

                return;
            case self::ATTRIBUTE_NAME:
                if ($space) {
                    $this->state = self::AFTER_ATTRIBUTE_NAME;
                } elseif ('=' === $char) {
                    $this->state = self::BEFORE_VALUE;
                } elseif ('>' === $char) {
                    $this->endTag();
                } elseif ('/' === $char) {
                    $this->state = self::TAG;
                } else {
                    $this->attribute .= $char;
                }

                return;
            case self::BEFORE_VALUE:
                if ('>' === $char) {
                    $this->endTag();
                } elseif (!$space) {
                    $quoted = '"' === $char || "'" === $char;
                    $this->quote = $quoted ? $char : '';
                    $this->value = $quoted ? '' : $char;
                    $this->valueLine = $this->line;
                    $this->valueHasHole = false;
                    $this->state = self::VALUE;
                }

                return;
            case self::VALUE:
                if ('' !== $this->quote ? $char === $this->quote : $space) {
                    $this->endValue();
                    $this->state = self::TAG;
                } elseif ('' === $this->quote && '>' === $char) {
                    $this->endValue();
                    $this->endTag();
                } else {
                    $this->value .= $char;
                }

                return;
            case self::COMMENT:
                $this->recent = substr($this->recent . $char, -3);
                if ('-->' === $this->recent) {
                    $this->state = self::TEXT;
                }

                return;
            case self::DECLARATION:
                if ('>' === $char) {
                    $this->state = self::TEXT;
                }

                return;
            case self::RAW_TEXT:
                $end = '</' . $this->tag;
                $this->recent = substr($this->recent . strtolower($char), -strlen($end));
                if ($end === $this->recent) {
                    $this->state = self::END_TAG;
                }

                return;
        }
    }

    /**
     * Starts the markup that begins with < and $next, if it is markup and not a < in the text.
     */
    private function startsMarkup(string $next): bool
    {
        if (str_starts_with($next, '!--')) {
            $state = self::COMMENT;
        } elseif (str_starts_with($next, '!') || str_starts_with($next, '?')) {
            $state = self::DECLARATION;
        } elseif (str_starts_with($next, '/')) {
            $state = self::END_TAG;
        } elseif ('' === $next || ctype_alpha($next[0])) {
            $state = self::TAG_NAME;
        } else {
            return false;
        }
        $this->endText();
        $this->state = $state;
        $this->tag = '';
        $this->recent = '';
        $this->inputValue = null;
        $this->inputType = null;

        return true;
    }

    private function endTag(): void
    {
        if ('input' === $this->tag && null !== $this->inputValue && self::hasLetter($this->inputValue[1])
            && !in_array($this->inputType ?? 'text', self::VALUELESS_INPUT_TYPES, true)) {
            $this->found[] = [$this->inputValue[0], sprintf('hard-coded text in the attribute value: "%s"', self::excerpt($this->inputValue[1]))];
        }
        $this->inputValue = null;
        $this->inputType = null;
        $this->state = in_array($this->tag, self::RAW_TEXT_ELEMENTS, true) ? self::RAW_TEXT : self::TEXT;
        $this->recent = '';
    }

    private function endValue(): void
    {
        $attribute = strtolower($this->attribute);
        if ('input' === $this->tag && 'value' === $attribute) {
            $this->inputValue = [$this->valueLine, $this->value];
        } elseif ('input' === $this->tag && 'type' === $attribute) {
            $this->inputType = $this->valueHasHole ? 'text' : strtolower(trim($this->value));
        } elseif ($this->isVisible($this->attribute) && self::hasLetter($this->value)) {
            $this->found[] = [$this->valueLine, sprintf('hard-coded text in the attribute %s: "%s"', $this->attribute, self::excerpt($this->value))];
        }
        $this->attribute = '';
        $this->value = '';
    }

    private function endText(): void
    {
        if (self::hasLetter($this->text)) {
            $this->found[] = [$this->textLine, sprintf('hard-coded text "%s"', self::excerpt($this->text))];
        }
        $this->text = '';
    }

    private function isVisible(string $attribute): bool
    {
        return 1 === preg_match(self::VISIBLE_ATTRIBUTES, $attribute);
    }
}
