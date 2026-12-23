<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\Http;

use GardenManager\Platform\Api\OpenApi\ApiOperation;
use GardenManager\Platform\Api\OpenApi\DeclaredProblem;
use GardenManager\Platform\Api\OpenApi\ProblemSource;

/**
 * The 401 of BearerChallenge, which every operation answers without an access token or with a refused one.
 */
final readonly class AuthenticationProblems implements ProblemSource
{
    public function problems(ApiOperation $operation): iterable
    {
        yield new DeclaredProblem(401, BearerChallenge::TYPE, BearerChallenge::TITLE, [
            'WWW-Authenticate' => ['description' => 'The Bearer challenge of RFC 6750, with error="invalid_token" for a refused token.', 'schema' => ['type' => 'string']],
        ]);
    }
}
