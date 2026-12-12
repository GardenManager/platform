<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The settings of a run, from the environment that tests/e2e/compose.yaml gives the runner.
 */
final class Environment
{
    public static function get(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || '' === $value) {
            throw new \RuntimeException(sprintf('%s is not set: run the suite with make test-e2e', $name));
        }

        return $value;
    }

    /**
     * The URL of $path in web.
     *
     * @return non-empty-string
     */
    public static function app(string $path = '/'): string
    {
        return rtrim(self::get('APP_URL'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * The URL of $path at the OIDC provider.
     *
     * @return non-empty-string
     */
    public static function provider(string $path = '/'): string
    {
        return rtrim(self::get('AUTH_URL'), '/') . '/' . ltrim($path, '/');
    }

    public static function artifacts(): string
    {
        return rtrim(self::get('E2E_ARTIFACTS'), '/');
    }
}
