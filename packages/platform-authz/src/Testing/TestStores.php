<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Testing;

use GardenManager\Platform\Authz\OpenFgaSettings;
use RuntimeException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Creates a store of its own for a test, with a model given as the JSON that `fga model transform --output-format
 * json` writes, and deletes it again, so that no tuple outlives its test.
 */
final readonly class TestStores
{
    public function __construct(
        private HttpClientInterface $http,
        private string $apiUrl,
    ) {}

    public function create(string $name, string $modelJson, float $timeout = OpenFgaSettings::DEFAULT_TIMEOUT): OpenFgaSettings
    {
        $store = $this->post('stores', json_encode(['name' => $name], JSON_THROW_ON_ERROR))['id'] ?? null;
        if (!is_string($store)) {
            throw new RuntimeException('OpenFGA created a store without an id.');
        }

        return new OpenFgaSettings($this->apiUrl, $store, $this->writeModel($store, $modelJson), $timeout);
    }

    /**
     * @return string the id of the model, now the latest of the store
     */
    public function writeModel(string $storeId, string $modelJson): string
    {
        $id = $this->post(sprintf('stores/%s/authorization-models', $storeId), $modelJson)['authorization_model_id'] ?? null;

        return is_string($id) ? $id : throw new RuntimeException('OpenFGA wrote a model without an id.');
    }

    public function delete(OpenFgaSettings $settings): void
    {
        $status = $this->http->request('DELETE', sprintf('%s/stores/%s', rtrim($this->apiUrl, '/'), $settings->storeId))->getStatusCode();
        if (204 !== $status && 404 !== $status) {
            throw new RuntimeException(sprintf('OpenFGA answered %d to the deletion of the store %s.', $status, $settings->storeId));
        }
    }

    /**
     * @param string $json the body, sent as it is: decoded, an empty object would become an empty list
     *
     * @return array<array-key, mixed>
     */
    private function post(string $path, string $json): array
    {
        $response = $this->http->request('POST', sprintf('%s/%s', rtrim($this->apiUrl, '/'), $path), [
            'body' => $json,
            'headers' => ['Content-Type' => 'application/json'],
        ]);
        if (201 !== $response->getStatusCode() && 200 !== $response->getStatusCode()) {
            throw new RuntimeException(sprintf('OpenFGA answered %d to POST %s: %s', $response->getStatusCode(), $path, $response->getContent(false)));
        }

        return $response->toArray();
    }
}
