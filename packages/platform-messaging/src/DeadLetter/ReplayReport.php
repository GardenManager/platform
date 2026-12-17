<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\DeadLetter;

/**
 * What one run of the replay did with the dead letters it read.
 */
final readonly class ReplayReport
{
    public function __construct(
        public int $replayed = 0,
        public int $left = 0,
        public int $waiting = 0,
    ) {}

    public function with(ReplayDecision $decision): self
    {
        return new self(
            $this->replayed + (ReplayDecision::Replay === $decision ? 1 : 0),
            $this->left + (ReplayDecision::Leave === $decision ? 1 : 0),
            $this->waiting + (ReplayDecision::Wait === $decision ? 1 : 0),
        );
    }
}
