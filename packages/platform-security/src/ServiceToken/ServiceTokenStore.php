<?php

declare(strict_types=1);

namespace GardenManager\Platform\Security\ServiceToken;

use GardenManager\Platform\Security\Oidc\OidcSettings;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Redis;
use RedisException;

/**
 * Shares the access token of a service among its processes, in Valkey until it expires.
 *
 * The value is the nonce and the XChaCha20-Poly1305 ciphertext of the token and its times in JSON, with the key name as
 * associated data. The encryption key derives from the client secret, so a token of an earlier secret is not found.
 */
final readonly class ServiceTokenStore
{
    public const string PREFIX = 'platform:service-token:';

    private const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

    /** The key in Valkey, one per provider, client and audience. */
    public string $name;
    private string $key;

    public function __construct(
        private Redis $redis,
        ServiceClient $client,
        OidcSettings $settings,
        private ClockInterface $clock,
    ) {
        $this->name = self::PREFIX . hash('sha256', implode("\n", [$settings->discoveryUrl, $client->id, $client->audience ?? '']));
        $this->key = hash_hkdf('sha256', $client->secret, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, self::PREFIX);
    }

    /**
     * The stored token, or null when there is none or it does not decrypt.
     *
     * @throws RedisException|InvalidArgumentException when Valkey cannot be reached
     */
    public function load(): ?ServiceToken
    {
        $stored = $this->redis->get($this->name);
        if (!is_string($stored) || strlen($stored) <= self::NONCE_BYTES) {
            return null;
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($stored, self::NONCE_BYTES), $this->name, substr($stored, 0, self::NONCE_BYTES), $this->key);
        $data = false === $plaintext ? null : json_decode($plaintext, true);
        if (!is_array($data)) {
            return null;
        }
        ['value' => $value, 'refreshAt' => $refreshAt, 'expiresAt' => $expiresAt] = $data + ['value' => null, 'refreshAt' => null, 'expiresAt' => null];

        return is_string($value) && '' !== $value && is_int($refreshAt) && is_int($expiresAt) ? new ServiceToken($value, $refreshAt, $expiresAt) : null;
    }

    /**
     * @throws RedisException|InvalidArgumentException when Valkey cannot be reached
     */
    public function save(ServiceToken $token): void
    {
        $lifetime = $token->expiresAt - $this->clock->now()->getTimestamp();
        if ($lifetime < 1) {
            return;
        }
        $nonce = random_bytes(self::NONCE_BYTES);
        $plaintext = json_encode(['value' => $token->value, 'refreshAt' => $token->refreshAt, 'expiresAt' => $token->expiresAt], JSON_THROW_ON_ERROR);
        $this->redis->set($this->name, $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $this->name, $nonce, $this->key), ['EX' => $lifetime]);
    }
}
