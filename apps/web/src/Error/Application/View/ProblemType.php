<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\View;

use Closure;
use GardenManager\Platform\ApiClient\Problem\Problem;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A problem type that a module knows: the text web shows for it and, optionally, how; without a presentation the rule
 * of its status applies.
 */
final readonly class ProblemType
{
    /**
     * @param non-empty-string                                         $type    the type member of the problem, such as plant-name-taken
     * @param TranslatableInterface|Closure(Problem): TranslatableInterface $message the text, or what makes it of an occurrence, such as of its Retry-After
     */
    public function __construct(
        public string $type,
        public TranslatableInterface|Closure $message,
        public ?Presentation $presentation = null,
    ) {}

    public function messageFor(Problem $problem): TranslatableInterface
    {
        return $this->message instanceof Closure ? ($this->message)($problem) : $this->message;
    }
}
