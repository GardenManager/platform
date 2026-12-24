<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Presentation;

use GardenManager\Platform\ApiClient\Problem\Problem;
use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\Presentation;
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
        yield new ProblemType('too-many-requests', static fn(Problem $problem): TranslatableMessage => ErrorTexts::wait($problem->retryAfter));
        yield new ProblemType('version-stale', new TranslatableMessage('problem.version_stale', domain: 'error'), Presentation::FormErrors);
        yield new ProblemType('idempotency-key-reused', new TranslatableMessage('problem.already_sent', domain: 'error'), Presentation::FormErrors);
        yield new ProblemType('idempotency-key-in-progress', new TranslatableMessage('problem.in_progress', domain: 'error'));
    }
}
