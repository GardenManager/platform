<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Platform\ApiClient\Problem\Problem;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Calls a service API through its HTTP client, usually a scoped client with the API's base URI, and returns the JSON
 * object of a successful answer, or the page of a list. A problem answer becomes the ApiProblemException of its status; a failed request, a
 * timeout, an error without a problem document and a success without a JSON object become ApiTransportFailed.
 */
final readonly class ApiClient
{
    private const string ACCEPT = 'application/json, ' . Problem::CONTENT_TYPE;

    public function __construct(
        private HttpClientInterface $client,
    ) {}

    /**
     * @param string       $url     relative to the base URI of the client, without a leading slash to keep its path
     * @param array<mixed> $options the options of the HTTP client
     *
     * @return array<string, mixed> the JSON object of the answer; empty for an answer without a body
     *
     * @throws ApiException
     */
    public function request(string $method, string $url, array $options = []): array
    {
        return $this->exchange($method, $url, $options)[2];
    }

    /**
     * GETs one resource with its ETag. A success without one is an ApiTransportFailed.
     *
     * @param string $url relative to the base URI of the client, without a leading slash to keep its path
     *
     * @throws ApiException
     */
    public function item(string $url): VersionedItem
    {
        [$url, $status, $object, $etag] = $this->exchange('GET', $url, []);

        return new VersionedItem($object, $etag ?? throw ApiTransportFailed::unexpectedResponse('GET', $url, $status, 'without an ETag'));
    }

    /**
     * POSTs the JSON object with an idempotency key, with which a repetition gets the first answer again.
     *
     * @param string               $url  relative to the base URI of the client, without a leading slash to keep its path
     * @param array<string, mixed> $json
     *
     * @return array<string, mixed> the JSON object of the answer
     *
     * @throws ApiException
     */
    public function create(string $url, string $idempotencyKey, array $json): array
    {
        return $this->request('POST', $url, ['json' => (object) $json, 'headers' => ['Idempotency-Key' => $idempotencyKey]]);
    }

    /**
     * PATCHes the fields as a JSON merge patch of the version that the ETag names; a later one is an
     * ApiPreconditionFailed.
     *
     * @param string               $url    relative to the base URI of the client, without a leading slash to keep its path
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed> the JSON object of the answer
     *
     * @throws ApiException
     */
    public function change(string $url, string $etag, array $fields): array
    {
        return $this->request('PATCH', $url, [
            'body' => json_encode((object) $fields, JSON_THROW_ON_ERROR),
            'headers' => ['Content-Type' => 'application/merge-patch+json', 'If-Match' => $etag],
        ]);
    }

    /**
     * GETs one page of a list: the answer is a JSON object {items, next, previous} as CursorPage reads it. A success
     * with any other body is an ApiTransportFailed.
     *
     * @param string       $url     relative to the base URI of the client, without a leading slash to keep its path
     * @param array<mixed> $options the options of the HTTP client, such as the query with the cursor and the sort
     *
     * @throws ApiException
     */
    public function page(string $url, array $options = []): CursorPage
    {
        [$url, $status, $object] = $this->exchange('GET', $url, $options);

        return CursorPage::fromMembers($object) ?? throw ApiTransportFailed::unexpectedResponse('GET', $url, $status, 'with a body that is not a page of a list');
    }

    /**
     * @param array<mixed> $options
     *
     * @return array{string, int, array<string, mixed>, string|null} the effective URL, the status, the JSON object and the ETag of a success
     *
     * @throws ApiException
     */
    private function exchange(string $method, string $url, array $options): array
    {
        $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
        $headers = array_filter($headers, static fn(mixed $value, int|string $name): bool => 'accept' !== strtolower(trim(
            is_string($name) ? $name : (is_string($value) ? explode(':', $value, 2)[0] : ''),
        )), ARRAY_FILTER_USE_BOTH);
        $options['headers'] = [...$headers, 'Accept' => self::ACCEPT];

        try {
            $response = $this->client->request($method, $url, $options);
            $location = $response->getInfo('url');
            $url = is_string($location) && '' !== $location ? $location : $url;
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $contentType = $headers['content-type'][0] ?? '';
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $exception) {
            throw ApiTransportFailed::transport($method, $url, $exception);
        }

        if ($status >= 200 && $status < 300) {
            $object = '' === $content ? [] : self::object($content);

            return [$url, $status, $object ?? throw ApiTransportFailed::unexpectedResponse($method, $url, $status, 'with a body that is not a JSON object'), $headers['etag'][0] ?? null];
        }
        $members = $status >= 400 && self::isProblem($contentType) ? self::object($content) : null;
        if (null === $members) {
            throw ApiTransportFailed::unexpectedResponse($method, $url, $status, 'without a problem document');
        }

        throw ApiProblemException::of($method, $url, Problem::fromMembers($status, $members, $headers['retry-after'][0] ?? null));
    }

    private static function isProblem(string $contentType): bool
    {
        return Problem::CONTENT_TYPE === strtolower(trim(explode(';', $contentType, 2)[0]));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function object(string $json): ?array
    {
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data) || ([] !== $data && array_is_list($data))) {
            return null;
        }
        $object = [];
        foreach ($data as $name => $value) {
            $object[(string) $name] = $value;
        }

        return $object;
    }
}
