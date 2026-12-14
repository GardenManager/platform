<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\Exception;

use GardenManager\Platform\Api\Exception\ProblemException;

final class InvalidBootstrapToken extends ProblemException
{
    public function __construct()
    {
        parent::__construct('The bootstrap token is invalid or no longer available.');
    }

    public function type(): string
    {
        return 'bootstrap-token-invalid';
    }

    public function title(): string
    {
        return 'Invalid bootstrap token';
    }

    public function status(): int
    {
        return 400;
    }
}
