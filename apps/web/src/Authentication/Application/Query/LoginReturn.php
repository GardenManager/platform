<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Application\Query;

use Symfony\Component\HttpFoundation\Request;

/**
 * Whether a login returns to a page that was asked for: the target of /login, or the page of a login that web
 * restarted because an API refused the access token of the session. A login that only follows a visit of a page
 * without a login asked for none.
 */
interface LoginReturn
{
    /**
     * Whether the login of $request, which returns to $url, returns to a page that was asked for. It answers once per
     * login: asking forgets it.
     */
    public function wasRequested(Request $request, string $url): bool;
}
