<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Workflow;

use GardenManager\Platform\Temporal\Activity\ActivityInProgress;
use LogicException;
use RuntimeException;
use Temporal\Activity\ActivityInterface;
use Temporal\Activity\ActivityMethod;
use Temporal\DataConverter\EncodedValues;
use Temporal\Exception\Client\ActivityCanceledException;
use Temporal\Exception\Failure\ApplicationFailure;

/**
 * Fails with the email address it is given in its exception, without TenantStep. Test environment only.
 */
#[ActivityInterface(prefix: 'failing.')]
final readonly class FailingActivity
{
    #[ActivityMethod(name: 'message')]
    public function message(string $email): never
    {
        throw new LogicException($email . ' is unknown.');
    }

    #[ActivityMethod(name: 'cause')]
    public function cause(string $email): never
    {
        throw new RuntimeException('It failed.', previous: new LogicException($email . ' is unknown.'));
    }

    #[ActivityMethod(name: 'details')]
    public function details(string $email): never
    {
        throw new ApplicationFailure($email . ' is unknown.', $email, false, EncodedValues::fromValues([$email]));
    }

    #[ActivityMethod(name: 'cancelled')]
    public function cancelled(): never
    {
        throw new ActivityCanceledException();
    }

    #[ActivityMethod(name: 'transient')]
    public function transient(string $email): never
    {
        throw ActivityInProgress::of('failing.transient', new RuntimeException($email . ' is unknown.'));
    }
}
