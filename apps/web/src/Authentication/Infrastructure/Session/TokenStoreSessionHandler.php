<?php

declare(strict_types=1);

namespace GardenManager\Web\Authentication\Infrastructure\Session;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use SessionHandlerInterface;
use SessionUpdateTimestampHandlerInterface;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;

/**
 * Stores sessions in Valkey and lets the tokens of a session live as long as the session: a write or a timestamp
 * update restarts their lifetime too, and destroying or emptying the session deletes them.
 */
final readonly class TokenStoreSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public function __construct(
        private RedisSessionHandler $sessions,
        private TokenStore $tokens,
    ) {}

    public function open(string $path, string $name): bool
    {
        return $this->sessions->open($path, $name);
    }

    public function close(): bool
    {
        return $this->sessions->close();
    }

    public function read(string $id): string|false
    {
        return $this->sessions->read($id);
    }

    public function write(string $id, string $data): bool
    {
        $written = $this->sessions->write($id, $data);
        if ('' === $data) {
            $this->tokens->delete($id);
        } else {
            $this->tokens->touch($id);
        }

        return $written;
    }

    public function destroy(string $id): bool
    {
        $destroyed = $this->sessions->destroy($id);
        $this->tokens->delete($id);

        return $destroyed;
    }

    public function gc(int $max_lifetime): int|false
    {
        return $this->sessions->gc($max_lifetime);
    }

    public function create_sid(): string
    {
        return $this->sessions->create_sid();
    }

    public function validateId(string $id): bool
    {
        return $this->sessions->validateId($id);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $updated = $this->sessions->updateTimestamp($id, $data);
        $this->tokens->touch($id);

        return $updated;
    }
}
