<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The settings of a run, from the environment of the runner: tests/e2e/compose.yaml gives those of the Compose stack.
 */
final class Environment
{
    /** How long a run waits for what the stack delivers asynchronously, unless E2E_ARRIVAL_SECONDS says otherwise. */
    public const int DEFAULT_ARRIVAL_SECONDS = 60;

    public static function get(string $name): string
    {
        $value = getenv($name);
        if (!is_string($value) || '' === $value) {
            throw new \RuntimeException(sprintf('%s is not set: run the suite with make test-e2e', $name));
        }

        return $value;
    }

    /**
     * The value of $name, or null when it is unset or empty.
     */
    public static function optional(string $name): ?string
    {
        $value = getenv($name);

        return is_string($value) && '' !== $value ? $value : null;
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
        return rtrim(self::get('PROVIDER_URL'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * The URL of $path in the Jaeger query API of the trace backend.
     *
     * @return non-empty-string
     */
    public static function traces(string $path): string
    {
        return rtrim(self::get('TRACES_URL'), '/') . '/' . ltrim($path, '/');
    }

    /**
     * How long a test waits for what the stack delivers asynchronously, such as an audit entry or a trace.
     */
    public static function arrivalSeconds(): int
    {
        $value = self::optional('E2E_ARRIVAL_SECONDS');
        if (null === $value) {
            return self::DEFAULT_ARRIVAL_SECONDS;
        }
        if (1 !== preg_match('/^[1-9][0-9]{0,3}$/D', $value)) {
            throw new \RuntimeException(sprintf('E2E_ARRIVAL_SECONDS is %s, not a whole number of seconds from 1 to 9999', $value));
        }

        return (int) $value;
    }

    /**
     * Whether a test opens a trace link of web in Grafana, unless OPEN_TRACE_LINK is false, as for a Grafana that asks
     * the runner to sign in.
     */
    public static function opensTraceLinks(): bool
    {
        $value = self::optional('OPEN_TRACE_LINK');

        return match ($value) {
            null, 'true' => true,
            'false' => false,
            default => throw new \RuntimeException(sprintf('OPEN_TRACE_LINK is %s, not true or false', $value)),
        };
    }

    public static function artifacts(): string
    {
        return rtrim(self::get('E2E_ARTIFACTS'), '/');
    }
}
