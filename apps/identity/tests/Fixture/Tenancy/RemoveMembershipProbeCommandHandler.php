<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tests\Fixture\Tenancy;

use Doctrine\DBAL\Connection;
use GardenManager\Identity\Tenancy\Application\MembershipRemoval;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Removes the membership through MembershipRemoval and records how many memberships of the user the transaction still
 * saw right after the revocation.
 */
#[AsMessageHandler(bus: 'command.bus')]
final class RemoveMembershipProbeCommandHandler
{
    public static ?int $rowsAfterRevocation = null;

    public function __construct(
        private readonly MembershipRemoval $removal,
        private readonly Connection $connection,
    ) {}

    public function __invoke(RemoveMembershipProbeCommand $command): void
    {
        $this->removal->remove($command->tenantId, $command->userId);
        $rows = $this->connection->createQueryBuilder()
            ->select('count(*)')
            ->from('membership')
            ->where('user_id = :user')
            ->setParameter('user', $command->userId->toRfc4122())
            ->fetchOne();
        self::$rowsAfterRevocation = is_numeric($rows) ? (int) $rows : null;
    }
}
