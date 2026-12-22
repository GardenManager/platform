<?php

declare(strict_types=1);

namespace GardenManager\Web\Tenancy\Infrastructure\Http;

use InvalidArgumentException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the token of an invitation link in the browser across the login, in a cookie of the invitation page alone, so
 * that neither a URL nor the session holds it. The value is the nonce and the XChaCha20-Poly1305 ciphertext of the
 * expiry and the token in base64url, with the name of the cookie as associated data.
 */
final readonly class InvitationCookie
{
    public const string NAME = '__Secure-gm_invitation';
    public const string PATH = '/invitation';
    /** The seconds in which the user signs in and accepts. */
    public const int LIFETIME = 3600;

    private const int NONCE_BYTES = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
    private const int EXPIRY_BYTES = 8;

    /**
     * @param string $key 32 bytes
     */
    public function __construct(
        #[SensitiveParameter]
        private string $key,
        private int $lifetime = self::LIFETIME,
    ) {
        if (SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES !== strlen($key)) {
            throw new InvalidArgumentException(sprintf('The key of the invitation cookie is not %d bytes; set WEB_TOKEN_KEY to 32 random bytes in base64.', SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES));
        }
    }

    public function keep(Response $response, #[SensitiveParameter] string $token): void
    {
        $expiry = time() + $this->lifetime;
        $nonce = random_bytes(self::NONCE_BYTES);
        $sealed = $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(pack('J', $expiry) . $token, self::NAME, $nonce, $this->key);
        $response->headers->setCookie(self::cookie(sodium_bin2base64($sealed, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING), $expiry));
    }

    public function forget(Response $response): void
    {
        $response->headers->setCookie(self::cookie(null, 1));
    }

    /**
     * The token that the browser keeps, or null when it keeps none, it is out of time or it does not decrypt.
     */
    public function token(Request $request): ?string
    {
        $value = $request->cookies->all()[self::NAME] ?? null;
        $sealed = is_string($value) && 1 === preg_match('/^(?:[A-Za-z0-9_-]{4})*(?:[A-Za-z0-9_-]{2,3})?$/D', $value) ? base64_decode(strtr($value, '-_', '+/'), true) : false;
        if (false === $sealed || strlen($sealed) <= self::NONCE_BYTES) {
            return null;
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($sealed, self::NONCE_BYTES), self::NAME, substr($sealed, 0, self::NONCE_BYTES), $this->key);
        if (false === $plaintext || strlen($plaintext) <= self::EXPIRY_BYTES) {
            return null;
        }
        $expiry = unpack('J', $plaintext)[1] ?? 0;

        return $expiry > time() ? substr($plaintext, self::EXPIRY_BYTES) : null;
    }

    /**
     * What tells the invitation of the token from any other without telling the token.
     */
    public function mark(#[SensitiveParameter] string $token): string
    {
        return hash_hmac('sha256', self::NAME . ':' . $token, $this->key);
    }

    private static function cookie(#[SensitiveParameter] ?string $value, int $expiry): Cookie
    {
        return Cookie::create(self::NAME, $value, $expiry, self::PATH, null, true, true, false, Cookie::SAMESITE_LAX);
    }
}
