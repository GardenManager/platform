<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Infrastructure\Demo;

use GardenManager\Web\Error\Application\Query\ProblemTypes;
use GardenManager\Web\Error\Application\View\ProblemType;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The problem types of the demo API that the component demo shows with texts of its own: a conflict as a toast and a
 * 404 as an error page, by the rules of their status.
 */
#[When(env: 'dev')]
#[When(env: 'test')]
final readonly class DemoProblemTypes implements ProblemTypes
{
    public function problemTypes(): iterable
    {
        yield new ProblemType(DemoApi::BED_RESTING, new TranslatableMessage('problem.bed_resting', domain: 'design_system'));
        yield new ProblemType(DemoApi::PLANT_GONE, new TranslatableMessage('problem.plant_gone', domain: 'design_system'));
    }
}
