<?php

declare(strict_types=1);

namespace GardenManager\Platform\Persistence\Schema;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

final readonly class TenantSchemaGuard
{
    /**
     * The rules an exception may name: the tenant table itself, the idempotency keys of platform-api, and a table that
     * also holds rows of no tenant, such as the outbox and the inbox of platform-messaging.
     */
    private const array RULES = ['tenant-root', 'nullable-idempotency-key', 'nullable-tenant'];

    public function __construct(private Connection $connection) {}

    /**
     * @return list<string>
     */
    public function violations(string $exceptions = '[]'): array
    {
        $this->validateExceptions($exceptions);
        $sql = file_get_contents(__DIR__ . '/tenant-schema.sql');
        if (false === $sql) {
            throw new RuntimeException('Cannot read tenant-schema.sql');
        }

        $violations = [];
        foreach ($this->connection->fetchFirstColumn($sql, [$exceptions]) as $message) {
            if (!is_string($message)) {
                throw new RuntimeException('Expected a tenant schema diagnostic');
            }
            $violations[] = $message;
        }

        return $violations;
    }

    private function validateExceptions(string $exceptions): void
    {
        $entries = json_decode($exceptions, flags: JSON_THROW_ON_ERROR);
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new InvalidArgumentException('Expected a JSON list of tenant schema exceptions');
        }

        $seen = [];
        foreach ($entries as $i => $entry) {
            $fields = [];
            foreach (['schema', 'table', 'rule', 'reason'] as $field) {
                if (!is_object($entry) || !is_string($entry->{$field} ?? null) || 1 !== preg_match('/\S/u', $entry->{$field})) {
                    throw new InvalidArgumentException(sprintf('Exception %d requires a non-blank %s', $i + 1, $field));
                }
                $fields[$field] = $entry->{$field};
            }
            if (!in_array($fields['rule'], self::RULES, true)) {
                throw new InvalidArgumentException(sprintf('Unknown rule in exception %d', $i + 1));
            }
            if (isset($seen[$fields['schema']][$fields['table']])) {
                throw new InvalidArgumentException(sprintf('Duplicate table in exception %d', $i + 1));
            }
            $seen[$fields['schema']][$fields['table']] = true;
        }
    }
}
