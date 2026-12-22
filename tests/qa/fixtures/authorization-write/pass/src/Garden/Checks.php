<?php

declare(strict_types=1);

namespace GardenManager\Garden;

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\TupleStore;

final class Checks
{
    public function holds(OpenFgaClient $openFga, TupleStore $tuples, string $tuple): bool
    {
        return $openFga->check($tuple) || in_array($tuple, $tuples->all(), true);
    }

    public function log(Journal $journal): void
    {
        $journal->write(['checked']);
    }
}
