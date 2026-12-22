<?php

declare(strict_types=1);

namespace GardenManager\Notification\Tests\Fixture\Mailer;

use RuntimeException;

/**
 * A mail server on this machine that gives these replies to its one client, whatever it is told, and then closes.
 */
final readonly class ScriptedMailServer
{
    public int $port;
    /** @var resource */
    private mixed $process;

    /**
     * @param list<string> $replies
     */
    public function __construct(array $replies)
    {
        $process = proc_open([PHP_BINARY, __DIR__ . '/mail-server.php', json_encode($replies, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w']], $pipes);
        if (!is_resource($process) || !is_resource($pipes[1] ?? null)) {
            throw new RuntimeException('The mail server did not start.');
        }
        $this->process = $process;
        $this->port = (int) fgets($pipes[1]);
        if ($this->port < 1) {
            throw new RuntimeException('The mail server has no port.');
        }
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
    }
}
