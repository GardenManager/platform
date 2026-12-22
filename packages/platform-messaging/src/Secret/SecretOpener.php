<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Secret;

use GardenManager\Platform\Messaging\Consumer\ConsumedEvent;
use GardenManager\Platform\Messaging\Consumer\UnprocessableEvent;
use SensitiveParameter;

/**
 * Opens the secrets that SecretSealer sealed for this service, with its private key.
 */
final readonly class SecretOpener
{
    /**
     * @param string $privateKey 32 bytes in base64
     */
    public function __construct(#[SensitiveParameter] private string $privateKey) {}

    /**
     * @param string $field the data field that holds the sealed value
     *
     * @throws UnprocessableEvent        when the value was not sealed for this field with the public key of this service
     * @throws PrivateKeyNotConfigured when this service has no usable private key, which meets every command
     */
    public function open(ConsumedEvent $event, string $field): string
    {
        $key = base64_decode($this->privateKey, true);
        if (false === $key || SODIUM_CRYPTO_BOX_SECRETKEYBYTES !== strlen($key)) {
            throw new PrivateKeyNotConfigured(sprintf('platform_messaging.secrets.private_key is not %d bytes in base64.', SODIUM_CRYPTO_BOX_SECRETKEYBYTES));
        }
        $value = $event->data->{$field} ?? null;
        $sealed = is_string($value) ? base64_decode($value, true) : false;
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($key, sodium_crypto_box_publickey_from_secretkey($key));
        $enclosed = false === $sealed ? false : sodium_crypto_box_seal_open($sealed, $pair);
        $secret = false === $enclosed ? null : new SealedField($event->type, $event->aggregateId, $field)->disclose($enclosed);

        return $secret ?? throw new UnprocessableEvent(sprintf('The field %s was not sealed for this command with the public key of this service.', $field));
    }
}
