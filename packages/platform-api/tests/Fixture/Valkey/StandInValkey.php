<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Tests\Fixture\Valkey;

use LogicException;

/**
 * A process in place of Valkey that a test ends and starts again on the same port. GET answers the number of the
 * connection since its start, and of the key LATE that key after the read timeout.
 */
final class StandInValkey
{
    public const string LATE = 'late';

    /** @var resource|null */
    private $process;

    public function __construct(
        public readonly int $port,
    ) {
        $this->start();
    }

    public static function onFreePort(): self
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            throw new LogicException('No port is free.');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return new self((int) substr($name, (int) strrpos($name, ':') + 1));
    }

    public function start(): void
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/server.php', (string) $this->port], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['OTEL_SDK_DISABLED' => 'true']);
        $this->process = false === $process ? throw new LogicException('The server did not start.') : $process;
        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $client = @stream_socket_client('tcp://127.0.0.1:' . $this->port, timeout: 0.1);
            if (false !== $client) {
                fclose($client);

                return;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        throw new LogicException('The server does not listen.');
    }

    /**
     * Ends the process, which closes its connections and refuses new ones.
     */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
        $this->process = null;
    }
}
