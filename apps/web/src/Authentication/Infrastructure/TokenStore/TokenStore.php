<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\TokenStore;

use InvalidArgumentException;
use JsonException;
use Redis;
use RuntimeException;
use SensitiveParameter;

/**
 * Keeps the tokens of a session in Valkey under web:tokens:<session id>, next to the session and not in it.
 *
 * The value is the nonce and the XChaCha20-Poly1305 ciphertext of the tokens in JSON, with the key name as
 * associated data, so that a value copied to another session does not decrypt.
 */
final readonly class TokenStore
{
    public const string PREFIX = 'web:tokens:';

    /**
     * @param string $key      32 bytes
     * @param int    $lifetime seconds without a request, as long as a session
     */
    public function __construct(
        private Redis $redis,
        #[SensitiveParameter]
        private string $key,
        private int $lifetime,
    ) {
        if (SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== strlen($key)) {
            throw new InvalidArgumentException(sprintf('The token key is not %d bytes; set WEB_TOKEN_KEY to 32 random bytes in base64.', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
        }
        if ($lifetime < 1) {
            throw new InvalidArgumentException('The lifetime of the tokens is not positive.');
        }
    }

    public function save(string $sessionId, OidcTokens $tokens): void
    {
        $name = self::name($sessionId);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plaintext = json_encode($tokens->toArray(), JSON_THROW_ON_ERROR);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $name, $nonce, $this->key);
        if (true !== $this->redis->set($name, $nonce . $ciphertext, ['EX' => $this->lifetime])) {
            throw new RuntimeException('Valkey did not store the tokens.');
        }
    }

    /**
     * The tokens of the session, or null when there are none or they do not decrypt with the key.
     */
    public function load(string $sessionId): ?OidcTokens
    {
        $name = self::name($sessionId);
        $value = $this->redis->get($name);
        if (!is_string($value) || strlen($value) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return null;
        }
        $nonce = substr($value, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = substr($value, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $name, $nonce, $this->key);
        if (false === $plaintext) {
            return null;
        }

        try {
            $data = json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? OidcTokens::fromArray($data) : null;
    }

    /**
     * Restarts the lifetime of the tokens, as a request does for the session.
     */
    public function touch(string $sessionId): void
    {
        $this->redis->expire(self::name($sessionId), $this->lifetime);
    }

    public function delete(string $sessionId): void
    {
        $this->redis->del(self::name($sessionId));
    }

    private static function name(string $sessionId): string
    {
        if ('' === $sessionId) {
            throw new InvalidArgumentException('The session id is empty.');
        }

        return self::PREFIX . $sessionId;
    }
}
