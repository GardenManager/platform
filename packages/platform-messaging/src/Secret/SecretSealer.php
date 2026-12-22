<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Secret;

use LogicException;
use SensitiveParameter;
use Symfony\Component\Uid\Ulid;

/**
 * Seals a secret that a command carries, such as a link, with the public key of the service that carries it out, so
 * that the outbox, the topic and its dead letters hold only what SecretOpener of that service opens. A sealed value
 * belongs to one field of one command.
 */
final readonly class SecretSealer
{
    /**
     * @param string $publicKey 32 bytes in base64
     */
    public function __construct(private string $publicKey) {}

    /**
     * @param string $type        the type of the command
     * @param Ulid   $aggregateId the aggregate the command is emitted for
     * @param string $field       the data field that takes the sealed value
     *
     * @return string base64
     */
    public function seal(string $type, Ulid $aggregateId, string $field, #[SensitiveParameter] string $secret): string
    {
        $key = base64_decode($this->publicKey, true);
        if (false === $key || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen($key)) {
            throw new LogicException(sprintf('platform_messaging.secrets.public_key is not %d bytes in base64.', SODIUM_CRYPTO_BOX_PUBLICKEYBYTES));
        }

        return base64_encode(sodium_crypto_box_seal(new SealedField($type, $aggregateId, $field)->enclose($secret), $key));
    }
}
