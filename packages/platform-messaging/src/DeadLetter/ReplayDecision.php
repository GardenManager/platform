<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

/**
 * What the replay does with a dead letter.
 */
enum ReplayDecision: string
{
    /** Sends the original record back to its topic and commits past the dead letter. */
    case Replay = 'replayed';
    /** Commits past the dead letter, which stays in the dead-letter topic. */
    case Leave = 'left';
    /** Stops the partition of the dead letter before it, so that the next run decides again. */
    case Wait = 'waiting';
}
