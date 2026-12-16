<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * The trace API did not answer, or answered with a server error, which a later attempt may not see.
 */
final class TracesUnavailable extends \RuntimeException {}
