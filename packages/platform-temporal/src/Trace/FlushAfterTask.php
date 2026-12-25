<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Trace;

use GardenManager\Platform\Observability\OpenTelemetry\Telemetry;
use Temporal\Plugin\WorkerPluginInterface;
use Temporal\Plugin\WorkerPluginTrait;
use Temporal\Worker\LoopInterface;
use Temporal\Worker\WorkerFactoryInterface;

/**
 * Exports the telemetry of a worker process at the end of each task, of a workflow or an activity: after the finalizers
 * of an activity and before RoadRunner gets the answer.
 */
final readonly class FlushAfterTask implements WorkerPluginInterface
{
    use WorkerPluginTrait;

    public function getName(): string
    {
        return 'garden-manager.flush-after-task';
    }

    public function run(WorkerFactoryInterface $factory, callable $next): int
    {
        if ($factory instanceof LoopInterface) {
            self::flushAtTheEndOfTheNextTask($factory);
        }

        return $next($factory);
    }

    /**
     * The loop runs a listener once and goes on until an event has none left, so the listener of the end comes from the
     * first event of each task, and that of the next task from the end.
     */
    private static function flushAtTheEndOfTheNextTask(LoopInterface $loop): void
    {
        $loop->once(LoopInterface::ON_SIGNAL, static function () use ($loop): void {
            $loop->once(LoopInterface::ON_FINALLY, static function () use ($loop): void {
                Telemetry::flushUnlessFailing();
                self::flushAtTheEndOfTheNextTask($loop);
            });
        });
    }
}
