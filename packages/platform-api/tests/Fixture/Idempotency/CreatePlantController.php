<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Idempotency;

use Doctrine\DBAL\Connection;
use GardenManager\Platform\Api\Tests\Fixture\PlantNotFound;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Uid\Ulid;

/**
 * Stores a plant with the name of the body under a new id and answers 201 with it as JSON, or as the answer that the
 * route default "answer" names, a streamed one or one whose body is not UTF-8; it fails after storing the plant when
 * the name is "fail".
 */
final readonly class CreatePlantController
{
    public function __construct(
        private Connection $connection,
    ) {}

    public function __invoke(Request $request): Response
    {
        $id = (string) new Ulid();
        $name = $request->getContent();
        $this->connection->insert(IdempotencyDatabase::PLANTS, ['id' => $id, 'name' => $name]);
        if ('fail' === $name) {
            throw new PlantNotFound('The plant failed after it was stored.');
        }

        return match ($request->attributes->get('answer')) {
            'streamed' => new StreamedResponse(static function () use ($id): void {
                echo $id;
            }, 201),
            'binary' => new Response("\xFF\xFE" . $id, 201, ['Content-Type' => 'application/octet-stream']),
            default => new JsonResponse(['id' => $id, 'name' => $name], 201, ['Location' => '/plants/' . $id, 'X-Not-Recorded' => 'yes']),
        };
    }
}
