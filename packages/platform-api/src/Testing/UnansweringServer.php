<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Testing;

use LogicException;

/**
 * A server on a local port that answers nothing, for the tests of what a client does with an unreachable server.
 */
final readonly class UnansweringServer
{
    /** Connections that fill the accept queue of a listener with the backlog 1. */
    private const int FILLING = 4;
    /** The error number of a connect that nobody answered. */
    private const int ETIMEDOUT = 110;

    /**
     * @param list<resource> $sockets
     */
    private function __construct(
        private array $sockets,
        private int $port,
    ) {}

    /**
     * A server to which no connect succeeds or is refused: its accept queue is full, so the kernel drops every SYN.
     *
     * @param int $port 0 takes a free one
     */
    public static function droppingConnects(int $port = 0): self
    {
        $listener = self::listen($port, 1);
        $address = 'tcp://' . stream_socket_get_name($listener, false);
        $clients = [];
        for ($i = 0; $i < self::FILLING; ++$i) {
            $clients[] = stream_socket_client($address, flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        }
        $probe = @stream_socket_client($address, $code, $message, 0.1);
        if (false !== $probe || self::ETIMEDOUT !== $code) {
            throw new LogicException('The server does not drop connects: ' . $message);
        }

        return new self([...array_filter($clients), $listener], self::portOf($listener));
    }

    /**
     * A server that takes connections and answers no command.
     */
    public static function silent(): self
    {
        $listener = self::listen(0, 16);

        return new self([$listener], self::portOf($listener));
    }

    public function redisUrl(): string
    {
        return 'redis://127.0.0.1:' . $this->port;
    }

    public function stop(): void
    {
        foreach ($this->sockets as $socket) {
            if (is_resource($socket)) {
                fclose($socket);
            }
        }
    }

    /**
     * @return resource
     */
    private static function listen(int $port, int $backlog)
    {
        $context = stream_context_create(['socket' => ['backlog' => $backlog]]);
        $listener = stream_socket_server('tcp://127.0.0.1:' . $port, $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if (false === $listener) {
            throw new LogicException('Cannot listen: ' . $message);
        }

        return $listener;
    }

    /**
     * @param resource $listener
     */
    private static function portOf($listener): int
    {
        $name = (string) stream_socket_get_name($listener, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
