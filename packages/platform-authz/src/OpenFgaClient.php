<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz;

use GardenManager\Platform\Authz\Exception\OpenFgaException;
use GardenManager\Platform\Authz\Exception\OpenFgaRequestRefused;
use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use InvalidArgumentException;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The thin client of the OpenFGA HTTP API. Every Check, BatchCheck and Write names the model of the settings, so a
 * newer model of the store changes nothing until the settings name it. Writes ignore a tuple that exists and a delete
 * of one that does not, so that writing a tuple again is harmless. Any failure is an OpenFgaException, never a denial
 * or a grant: OpenFgaUnavailable for one that may pass, OpenFgaRequestRefused for one that the same request meets again.
 */
final readonly class OpenFgaClient
{
    /** The default of OPENFGA_MAX_CHECKS_PER_BATCH_CHECK; batchCheck() sends larger batches as several requests. */
    public const int MAX_CHECKS_PER_BATCH = 50;
    /** The default of OPENFGA_MAX_TUPLES_PER_WRITE, the writes and deletes of one Write together. */
    public const int MAX_TUPLES_PER_WRITE = 100;
    public const int MAX_PAGE_SIZE = 100;

    public function __construct(
        private HttpClientInterface $http,
        public OpenFgaSettings $settings,
    ) {}

    /**
     * @throws OpenFgaException
     */
    public function check(TupleKey $tuple, Consistency $consistency = Consistency::MinimizeLatency): bool
    {
        $answer = $this->answer('Check', $this->send('Check', 'check', [
            'authorization_model_id' => $this->settings->modelId,
            'tuple_key' => $tuple->toArray(),
            'consistency' => $consistency->value,
        ]));

        return is_bool($answer['allowed'] ?? null) ? $answer['allowed'] : throw OpenFgaUnavailable::unexpectedResponse('Check', 200, 'without a boolean allowed');
    }

    /**
     * Checks every tuple, in concurrent requests of at most MAX_CHECKS_PER_BATCH checks each; one check that fails
     * fails them all.
     *
     * @param list<TupleKey> $tuples
     *
     * @return list<bool> whether each tuple is allowed, in the order of the tuples
     *
     * @throws OpenFgaException
     */
    public function batchCheck(array $tuples, Consistency $consistency = Consistency::MinimizeLatency): array
    {
        $requests = [];
        foreach (array_chunk($tuples, self::MAX_CHECKS_PER_BATCH) as $chunk) {
            $checks = [];
            foreach ($chunk as $index => $tuple) {
                $checks[] = ['tuple_key' => $tuple->toArray(), 'correlation_id' => (string) $index];
            }
            $requests[] = [count($chunk), $this->send('BatchCheck', 'batch-check', [
                'authorization_model_id' => $this->settings->modelId,
                'checks' => $checks,
                'consistency' => $consistency->value,
            ])];
        }

        $allowed = [];
        $failure = null;
        foreach ($requests as [$count, $response]) {
            if (null !== $failure) {
                $response->cancel();

                continue;
            }
            try {
                $result = $this->answer('BatchCheck', $response)['result'] ?? null;
                for ($index = 0; $index < $count; ++$index) {
                    $allowed[] = self::batchItem(is_array($result) ? ($result[$index] ?? null) : null);
                }
            } catch (OpenFgaException $exception) {
                $failure = $exception;
            }
        }

        return null === $failure ? $allowed : throw $failure;
    }

    /**
     * Writes and deletes tuples in one transaction: all of them or, when OpenFGA refuses one, none. A tuple that
     * exists is not written again and a missing one is not deleted, without an error.
     *
     * @param list<TupleKey> $writes
     * @param list<TupleKey> $deletes
     *
     * @throws OpenFgaException
     */
    public function write(array $writes = [], array $deletes = []): void
    {
        if ([] === $writes && [] === $deletes) {
            return;
        }
        $body = ['authorization_model_id' => $this->settings->modelId];
        if ([] !== $writes) {
            $body['writes'] = ['tuple_keys' => array_map(static fn(TupleKey $tuple): array => $tuple->toArray(), $writes), 'on_duplicate' => 'ignore'];
        }
        if ([] !== $deletes) {
            $body['deletes'] = ['tuple_keys' => array_map(static fn(TupleKey $tuple): array => $tuple->toArray(), $deletes), 'on_missing' => 'ignore'];
        }
        $this->answer('Write', $this->send('Write', 'write', $body));
    }

    /**
     * Reads one page of the stored tuples that the filter selects, or of every tuple of the store without one. It
     * reads tuples only: nothing of the model is evaluated.
     *
     * @throws OpenFgaException
     */
    public function read(?TupleFilter $filter = null, int $pageSize = self::MAX_PAGE_SIZE, ?string $continuationToken = null, Consistency $consistency = Consistency::MinimizeLatency): TuplePage
    {
        if ($pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE) {
            throw new InvalidArgumentException(sprintf('The page size %d of a Read is not between 1 and %d.', $pageSize, self::MAX_PAGE_SIZE));
        }
        $body = ['page_size' => $pageSize, 'consistency' => $consistency->value];
        if (null !== $filter) {
            $body['tuple_key'] = $filter->toArray();
        }
        if (null !== $continuationToken && '' !== $continuationToken) {
            $body['continuation_token'] = $continuationToken;
        }
        $answer = $this->answer('Read', $this->send('Read', 'read', $body));

        $tuples = [];
        foreach (is_array($answer['tuples'] ?? null) ? $answer['tuples'] : [] as $tuple) {
            $key = is_array($tuple) && is_array($tuple['key'] ?? null) ? $tuple['key'] : [];
            if (!is_string($key['user'] ?? null) || !is_string($key['relation'] ?? null) || !is_string($key['object'] ?? null)) {
                throw OpenFgaUnavailable::unexpectedResponse('Read', 200, 'with a tuple without its user, relation and object');
            }
            $tuples[] = new TupleKey($key['user'], $key['relation'], $key['object']);
        }
        $token = $answer['continuation_token'] ?? null;

        return new TuplePage($tuples, is_string($token) && '' !== $token ? $token : null);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws OpenFgaUnavailable
     */
    private function send(string $operation, string $path, array $body): ResponseInterface
    {
        try {
            return $this->http->request('POST', $this->settings->storeUrl($path), [
                'json' => $body,
                'headers' => ['Accept' => 'application/json'],
                'auth_bearer' => $this->settings->apiToken,
                'timeout' => $this->settings->timeout,
                'max_duration' => $this->settings->timeout,
            ]);
        } catch (TransportExceptionInterface $exception) {
            throw OpenFgaUnavailable::transport($operation, $exception);
        }
    }

    /**
     * @return array<array-key, mixed> the JSON object of a success
     *
     * @throws OpenFgaException
     */
    private function answer(string $operation, ResponseInterface $response): array
    {
        try {
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $exception) {
            throw OpenFgaUnavailable::transport($operation, $exception);
        }
        $object = self::object($content);
        if ($status >= 200 && $status < 300) {
            return $object ?? throw OpenFgaUnavailable::unexpectedResponse($operation, $status, 'with a body that is not a JSON object');
        }
        if (null === $object || !is_string($object['code'] ?? null)) {
            throw OpenFgaUnavailable::unexpectedResponse($operation, $status, 'without an OpenFGA error');
        }
        $code = $object['code'];
        $message = is_string($object['message'] ?? null) ? $object['message'] : '';
        if ($status >= 500 || 429 === $status || 422 === $status || (409 === $status && 'aborted' === $code)) {
            throw OpenFgaUnavailable::error($operation, $status, $code, $message);
        }

        throw new OpenFgaRequestRefused($operation, $status, $code, $message);
    }

    /**
     * @throws OpenFgaException
     */
    private static function batchItem(mixed $item): bool
    {
        if (is_array($item) && is_bool($item['allowed'] ?? null)) {
            return $item['allowed'];
        }
        $error = is_array($item) && is_array($item['error'] ?? null) ? $item['error'] : null;
        if (null === $error) {
            throw OpenFgaUnavailable::unexpectedResponse('BatchCheck', 200, 'without the result of a check');
        }
        $message = is_string($error['message'] ?? null) ? $error['message'] : '';
        if (is_string($error['input_error'] ?? null)) {
            throw new OpenFgaRequestRefused('BatchCheck', 200, $error['input_error'], $message);
        }

        throw OpenFgaUnavailable::error('BatchCheck', 200, is_string($error['internal_error'] ?? null) ? $error['internal_error'] : 'unknown', $message);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private static function object(string $json): ?array
    {
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) && ([] === $data || !array_is_list($data)) ? $data : null;
    }
}
