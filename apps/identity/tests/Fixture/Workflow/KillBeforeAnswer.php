<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use Psr\Log\LoggerInterface;
use Temporal\Activity;
use Temporal\Interceptor\ActivityInbound\ActivityInput;
use Temporal\Interceptor\ActivityInboundInterceptor;

/**
 * Kills the process of the worker by SIGKILL once an activity committed its work and before Temporal gets the answer, as
 * a crash would: once for every file /tmp/kill-before-answer/<name of the activity>. Dev and test environments only.
 */
final readonly class KillBeforeAnswer implements ActivityInboundInterceptor
{
    private const string DIRECTORY = '/tmp/kill-before-answer/';

    public function __construct(
        private ActivityInboundInterceptor $interceptor,
        private LoggerInterface $logger,
    ) {}

    public function handleActivityInbound(ActivityInput $input, callable $next): mixed
    {
        $result = $this->interceptor->handleActivityInbound($input, $next);
        $activity = Activity::getInfo()->type->name;
        if (is_file(self::DIRECTORY . $activity) && unlink(self::DIRECTORY . $activity)) {
            $this->logger->warning('Killing the worker before it answers {activity}.', ['activity' => $activity]);
            posix_kill(posix_getpid(), SIGKILL);
        }

        return $result;
    }
}
