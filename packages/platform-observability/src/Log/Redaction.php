<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

/**
 * What a log record must not carry: the value of a key that names a credential, at any depth, and in any string a
 * JWT, the value of an Authorization, Cookie, Set-Cookie or API key header line, the credentials of a Bearer or Basic
 * authorization, and the value of a URL parameter that holds a code, a state, a secret or a token.
 */
final readonly class Redaction
{
    public const string REDACTED = '[redacted]';

    /**
     * Endings of a key, lowercased and without separators, whose value is a credential.
     */
    private const array SENSITIVE_KEY_SUFFIXES = [
        'apikey',
        'authorization',
        'cookie',
        'cookies',
        'credentials',
        'passwd',
        'password',
        'phpauthpw',
        'secret',
        'secrets',
        'token',
        'tokens',
    ];

    /**
     * A credential after Bearer or Basic has 16 characters at least, one of them a digit, unlike a word of a sentence.
     */
    private const array TEXT_PATTERNS = [
        '/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/' => self::REDACTED,
        '/\b((?:proxy-)?authorization|(?:set-)?cookie|(?:x-)?api-key)([ \t]*:[ \t]*)[^\r\n]*/i' => '$1$2' . self::REDACTED,
        '/\b(bearer|basic)(\s+)(?=[A-Za-z0-9._~+\/-]{16})(?=[A-Za-z._~+\/-]*[0-9])[A-Za-z0-9._~+\/-]+=*/i' => '$1$2' . self::REDACTED,
        '/([?&#](?:code|state|session_state|password|client_secret|[A-Za-z0-9_.-]*token)=)[^&#\s"\'<>]*/i' => '$1' . self::REDACTED,
    ];

    public function isSensitiveKey(int|string $key): bool
    {
        $name = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $key));
        return array_any(self::SENSITIVE_KEY_SUFFIXES, fn($suffix) => str_ends_with($name, $suffix));
    }

    public function text(string $text): string
    {
        return (string) preg_replace(array_keys(self::TEXT_PATTERNS), array_values(self::TEXT_PATTERNS), $text);
    }

    /**
     * A normalized value, such as the context of a record, with every credential replaced.
     */
    public function value(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->text($value);
        }
        if (!is_array($value)) {
            return $value;
        }
        $redacted = [];
        foreach ($value as $key => $item) {
            $redacted[$key] = null !== $item && $this->isSensitiveKey($key) ? self::REDACTED : $this->value($item);
        }

        return $redacted;
    }
}
