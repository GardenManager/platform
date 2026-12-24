<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Marks a Doctrine entity whose creation, changes and deletion each command records as an audit event of its tenant,
 * under the resource type <service>.<resource>, such as identity.tenant. The entity maps its tenant to the column
 * tenant_id and has one identifier besides its tenant, or its tenant as its identifier. An entity of the cell belongs to
 * no tenant: it maps none, has one identifier, and its changes go to the audit log of the cell.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Audited
{
    public const string RESOURCE_TYPE = '/^[a-z][a-z0-9-]*[.][a-z][a-z0-9-]*$/D';

    public function __construct(
        public string $resourceType,
        public bool $cell = false,
    ) {
        if (1 !== preg_match(self::RESOURCE_TYPE, $resourceType)) {
            throw new InvalidArgumentException(sprintf('"%s" is no resource type of the form <service>.<resource>.', $resourceType));
        }
    }
}
