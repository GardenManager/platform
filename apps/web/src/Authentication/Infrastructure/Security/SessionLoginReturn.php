<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Security;

use GardenManager\Web\Authentication\Application\Query\LoginReturn;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Keeps the page that a login was asked to return to in the session, which the login keeps, by its path and query.
 */
final readonly class SessionLoginReturn implements LoginReturn
{
    private const string ATTRIBUTE = 'authentication.requested_return';

    /**
     * Marks $url as the page the next login of $session was asked to return to.
     */
    public static function request(SessionInterface $session, string $url): void
    {
        $session->set(self::ATTRIBUTE, self::page($url));
    }

    public static function forget(SessionInterface $session): void
    {
        $session->remove(self::ATTRIBUTE);
    }

    public function wasRequested(Request $request, string $url): bool
    {
        if (!$request->hasSession()) {
            return false;
        }
        $requested = $request->getSession()->remove(self::ATTRIBUTE);

        return is_string($requested) && $requested === self::page($url);
    }

    /**
     * The path and the query of a URL or of a path of web.
     */
    private static function page(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return (is_string($path) && '' !== $path ? $path : '/') . (is_string($query) && '' !== $query ? '?' . $query : '');
    }
}
