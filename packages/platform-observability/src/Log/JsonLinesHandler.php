<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use GardenManager\PHPStan\WorkerState;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Writes every record as a JSON line to the standard output, or to the standard error in a console command. Each
 * write holds a lock on a file in the temporary directory, which every handler opens itself: the worker threads share
 * one description of the standard output, so a lock on it would not keep their lines apart, and a pipe takes a line
 * longer than 4 KiB in parts.
 */
#[WorkerState(reason: 'The file lock handle belongs to the worker and each write releases the lock.')]
final class JsonLinesHandler extends StreamHandler
{
    private const string LOCK_FILE = 'garden-manager-json-lines.lock';

    /** @var resource|false|null false when the lock file cannot be opened */
    private $lock;

    /**
     * @param resource|string|null $stream   null for the standard output of the server
     * @param string|null          $lockFile null for a file in the temporary directory
     */
    public function __construct(
        int|string|Level $level,
        private readonly HealthCheckRequests $healthChecks = new HealthCheckRequests(),
        mixed $stream = null,
        private readonly ?string $lockFile = null,
    ) {
        parent::__construct($stream ?? ('cli' === \PHP_SAPI ? 'php://stderr' : 'php://stdout'), $level);
        $this->setFormatter(new JsonLineFormatter());
    }

    public function isHandling(LogRecord $record): bool
    {
        return parent::isHandling($record)
            && ($record->level->isHigherThan(Level::Notice) || !$this->healthChecks->isCurrent());
    }

    /**
     * Keeps a stream it was given open: a record logged after the close, such as one from a destructor at shutdown,
     * still reaches it.
     */
    public function close(): void
    {
        if (null !== $this->getUrl()) {
            parent::close();
        }
    }

    /**
     * @param resource $stream
     */
    protected function streamWrite($stream, LogRecord $record): void
    {
        $lock = $this->lock();
        if (null === $lock) {
            parent::streamWrite($stream, $record);

            return;
        }
        flock($lock, \LOCK_EX);
        try {
            parent::streamWrite($stream, $record);
        } finally {
            flock($lock, \LOCK_UN);
        }
    }

    /**
     * @return resource|null
     */
    private function lock()
    {
        if (null === $this->lock) {
            $path = $this->lockFile ?? sys_get_temp_dir() . '/' . self::LOCK_FILE;
            set_error_handler(static fn(): bool => true);
            try {
                $lock = fopen($path, 'c');
                $this->lock = false === $lock ? fopen($path, 'r') : $lock;
            } finally {
                restore_error_handler();
            }
            if (false === $this->lock) {
                error_log(sprintf('The JSON lines are written without a lock: %s cannot be opened, so lines longer than 4 KiB of concurrent worker threads may interleave.', $path));
            }
        }

        return false === $this->lock ? null : $this->lock;
    }
}
