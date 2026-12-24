<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Changes the tokens that web keeps for a session in Valkey, which no flow of the stack does on demand. It needs the
 * Valkey and the token key of the local stack, which tests/e2e/compose.yaml gives the runner.
 */
final class StoredTokens
{
    private const string PREFIX = 'web:tokens:';

    /**
     * Lets the access token of the session expire and replaces its refresh token with one that the provider refuses.
     */
    public static function refuseRefresh(string $sessionId): void
    {
        $valkey = new \Redis();
        $valkey->connect(Environment::get('VALKEY_HOST'));
        $name = self::PREFIX . $sessionId;
        $key = base64_decode(Environment::get('WEB_TOKEN_KEY'), true);
        $value = $valkey->get($name);
        if (!is_string($key) || !is_string($value)) {
            throw new \RuntimeException('WEB_TOKEN_KEY is not base64, or the session has no tokens in Valkey.');
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($value, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
            $name,
            substr($value, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
            $key,
        );
        $tokens = false === $plaintext ? null : json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($tokens)) {
            throw new \RuntimeException('The tokens of the session do not decrypt with WEB_TOKEN_KEY.');
        }
        $changed = json_encode([...$tokens, 'access_token_expires_at' => time() - 1, 'refresh_token' => 'not-a-refresh-token'], JSON_THROW_ON_ERROR);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        if (true !== $valkey->set($name, $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($changed, $name, $nonce, $key), ['KEEPTTL'])) {
            throw new \RuntimeException('Valkey did not store the changed tokens.');
        }
    }
}
