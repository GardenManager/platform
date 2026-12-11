<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Log;

use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Writes every record as a JSON line to the standard output, or to the standard error in a console command. Each write
 * holds a lock: the lines of concurrent worker threads must not interleave.
 */
final class JsonLinesHandler extends StreamHandler
{
    /**
     * @param resource|string|null $stream null for the standard output of the server
     */
    public function __construct(
        int|string|Level $level,
        private readonly HealthCheckRequests $healthChecks = new HealthCheckRequests(),
        mixed $stream = null,
    ) {
        parent::__construct($stream ?? ('cli' === \PHP_SAPI ? 'php://stderr' : 'php://stdout'), $level, useLocking: true);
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
}
