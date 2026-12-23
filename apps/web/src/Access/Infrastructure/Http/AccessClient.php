<?php

declare(strict_types=1);

namespace GardenManager\Web\Access\Infrastructure\Http;

use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Pagination\CursorPage;
use GardenManager\Platform\ApiClient\VersionedItem;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Calls the API of identity for a typed client of the Access module. What it read is read once per request, as the page of
 * web and its table ask for the same page of a list, until a call changes something.
 */
#[Exclude]
final class AccessClient implements ResetInterface
{
    private readonly ApiClient $api;

    /** @var array<string, array<string, mixed>> the answers by their path and query */
    private array $read = [];

    public function __construct(HttpClientInterface $client)
    {
        $this->api = new ApiClient($client);
    }

    /**
     * The client for a call that changes something, after which everything is read again.
     */
    public function changing(): ApiClient
    {
        $this->reset();

        return $this->api;
    }

    public function reset(): void
    {
        $this->read = [];
    }

    /**
     * One resource with its ETag, always as it is now.
     */
    public function item(string $path): VersionedItem
    {
        return $this->api->item($path);
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    public function read(string $path, array $query = []): array
    {
        return $this->read[$path . '?' . http_build_query($query)] ??= $this->api->request('GET', $path, ['query' => $query]);
    }

    /**
     * The first page of a list, or the page of $cursor.
     *
     * @param array<string, string> $query
     */
    public function page(string $path, ?string $cursor, array $query = []): CursorPage
    {
        $answer = $this->read($path, [...$query, ...(null === $cursor || '' === $cursor ? [] : ['cursor' => $cursor])]);

        return CursorPage::fromMembers($answer) ?? throw self::unexpected($path, 'a body that is not a page of a list');
    }

    public static function unexpected(string $path, string $what, string $method = 'GET'): ApiTransportFailed
    {
        return ApiTransportFailed::unexpectedResponse($method, $path, 'POST' === $method ? 201 : 200, 'with ' . $what);
    }
}
