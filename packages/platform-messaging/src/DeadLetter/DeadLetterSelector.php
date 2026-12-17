<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

/**
 * The rule of a service for the dead letters of its consumer: which go back to their topic, which stay, and which
 * wait for a later run. The replay offers it only the dead letters its consumer group wrote for one of its topics.
 */
interface DeadLetterSelector
{
    public function select(DeadLetterRecord $letter): ReplayDecision;
}
