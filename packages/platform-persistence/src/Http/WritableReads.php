<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Http;

/**
 * The routes whose safe requests write in the transaction of the request, such as the record of a sensitive read.
 */
interface WritableReads
{
    public function includes(string $route): bool;
}
