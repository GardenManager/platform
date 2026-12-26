<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use InvalidArgumentException;

/**
 * The files of a mutual TLS connection to Temporal, in PEM: the CA of the server, and the certificate of the client with
 * its key. They are read for each new connection, so a renewed certificate is used without a restart.
 */
final readonly class ClientCertificate
{
    public function __construct(
        private string $caFile,
        private string $certificateFile,
        private string $keyFile,
    ) {}

    /**
     * Null when no file is named, as for the Temporal of development, which has no TLS.
     */
    public static function fromFiles(string $caFile, string $certificateFile, string $keyFile): ?self
    {
        $named = array_filter([$caFile, $certificateFile, $keyFile], static fn(string $file): bool => '' !== $file);
        if ([] === $named) {
            return null;
        }
        if (3 !== count($named)) {
            throw new InvalidArgumentException('TLS to Temporal needs the CA of the server, the certificate of the client and its key; one of the three is missing.');
        }

        return new self($caFile, $certificateFile, $keyFile);
    }

    /**
     * @return array{crt: non-empty-string, clientKey: non-empty-string, clientPem: non-empty-string} the arguments of
     *                                                                                                BaseClient::createSSL()
     */
    public function read(): array
    {
        return ['crt' => self::content($this->caFile), 'clientKey' => self::content($this->keyFile), 'clientPem' => self::content($this->certificateFile)];
    }

    /**
     * @return non-empty-string
     */
    private static function content(string $file): string
    {
        $content = is_file($file) ? file_get_contents($file) : false;

        return is_string($content) && '' !== $content ? $content : throw new InvalidArgumentException(sprintf('The TLS file "%s" for Temporal is missing or empty.', $file));
    }
}
