<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * Where the client finds its store and the model it pins: the API URL, the store id and the model id that
 * `make fga-apply` writes for a Compose project, the timeout of every call, and the preshared key of a server that asks
 * for one, as that of a cell does.
 */
final readonly class OpenFgaSettings
{
    public const float DEFAULT_TIMEOUT = 1.0;

    public ?string $apiToken;

    /**
     * @param float       $timeout  in seconds, the most a call may take, connecting included
     * @param string|null $apiToken null or empty for a server without authentication
     */
    public function __construct(
        public string $apiUrl,
        public string $storeId,
        public string $modelId,
        public float $timeout = self::DEFAULT_TIMEOUT,
        #[SensitiveParameter]
        ?string $apiToken = null,
    ) {
        if (1 !== preg_match('#^https?://[^/?\#]+(/[^?\#]*)?$#', $apiUrl)) {
            throw new InvalidArgumentException(sprintf('The OpenFGA API URL "%s" is no http or https URL without a query.', $apiUrl));
        }
        foreach (['store' => $storeId, 'model' => $modelId] as $name => $id) {
            if (1 !== preg_match('/^[0-9A-HJKMNP-TV-Z]{26}$/', $id)) {
                throw new InvalidArgumentException(sprintf('The OpenFGA %s id "%s" is no ULID.', $name, $id));
            }
        }
        if (!($timeout > 0)) {
            throw new InvalidArgumentException('The timeout of the OpenFGA calls is not positive.');
        }
        if (1 !== preg_match('/^[!-~]*$/D', $apiToken ?? '')) {
            throw new InvalidArgumentException('OPENFGA_API_TOKEN holds a space or a character that no HTTP header may hold.');
        }
        $this->apiToken = '' === $apiToken ? null : $apiToken;
    }

    /**
     * @param array<string, mixed> $environment such as getenv() or $_SERVER
     */
    public static function fromEnvironment(array $environment, float $timeout = self::DEFAULT_TIMEOUT): self
    {
        $value = static function (string $name) use ($environment): string {
            $value = $environment[$name] ?? null;

            return is_string($value) && '' !== $value ? $value : throw new InvalidArgumentException(sprintf('%s is not set; make fga-apply writes it.', $name));
        };

        $token = $environment['OPENFGA_API_TOKEN'] ?? null;

        return new self($value('OPENFGA_API_URL'), $value('OPENFGA_STORE_ID'), $value('OPENFGA_MODEL_ID'), $timeout, is_string($token) ? $token : null);
    }

    public function storeUrl(string $path): string
    {
        return sprintf('%s/stores/%s/%s', rtrim($this->apiUrl, '/'), $this->storeId, $path);
    }
}
