<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\System;

use Doctrine\DBAL\Connection;

/**
 * The connection of the system role, which bypasses row-level security: for the jobs that are cross-tenant by design.
 * It is not one of Doctrine's connections, so neither the registry nor the autowiring of a Connection gives it, and
 * the container refuses to build when a request handler reaches it.
 */
final class SystemConnection extends Connection {}
