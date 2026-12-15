<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Presentation;

use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\ProblemType;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The problem types that the shared packages answer in every service API, rather than one module of web.
 */
final readonly class PlatformProblemTypes implements ProblemTypes
{
    public function problemTypes(): iterable
    {
        yield new ProblemType('event-too-large', new TranslatableMessage('problem.event_too_large', domain: 'error'));
    }
}
