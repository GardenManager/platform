<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\View;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A problem type that a module knows: the text web shows for it and, optionally, how; without a presentation the rule
 * of its status applies.
 */
final readonly class ProblemType
{
    /**
     * @param non-empty-string $type the type member of the problem, such as plant-name-taken
     */
    public function __construct(
        public string $type,
        public TranslatableInterface $message,
        public ?Presentation $presentation = null,
    ) {}
}
