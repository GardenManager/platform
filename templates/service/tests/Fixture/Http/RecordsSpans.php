<?php

declare(strict_types=1);

namespace GardenManager\Skeleton\Tests\Fixture\Http;

use GardenManager\Platform\Observability\Testing\RecordedSpans;
use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * Records the spans of each test in memory, from before its setUp() to after its tearDown(). A request that writes to
 * the outbox needs the span of its server, which the qa container, whose SDK is disabled, gives only while spans are
 * recorded.
 */
trait RecordsSpans
{
    private ?RecordedSpans $recordedSpans = null;

    #[Before]
    public function startRecordingSpans(): void
    {
        $this->recordedSpans = RecordedSpans::start();
    }

    #[After]
    public function stopRecordingSpans(): void
    {
        $this->recordedSpans?->stop();
        $this->recordedSpans = null;
    }

    private function recordedSpans(): RecordedSpans
    {
        return $this->recordedSpans ?? throw new LogicException('No spans are recorded outside a test.');
    }
}
