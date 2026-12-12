<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Application\Query;

use GardenManager\Web\Error\Application\View\ProblemType;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The problem types of the service APIs that a module shows with a text of its own. Every implementation is collected
 * without configuration; a type belongs to one module only.
 */
#[AutoconfigureTag]
interface ProblemTypes
{
    /**
     * @return iterable<ProblemType>
     */
    public function problemTypes(): iterable;
}
