<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Rows of identity and tuples of OpenFGA that a test stores as identity would, where no flow of the stack stores them
 * yet. It needs the database and OpenFGA of the local stack, which tests/e2e/compose.yaml gives the runner.
 */
final class IdentityStore
{
    private const string CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /**
     * The database of identity as its app role.
     */
    public static function database(): \PDO
    {
        return new \PDO(Environment::get('IDENTITY_DATABASE_URL'), options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * The principal id of the user record that the user's first login made.
     */
    public static function principalOf(\PDO $database, NewUser $user): string
    {
        $principalId = self::run($database, 'SELECT principal_id FROM app_user WHERE email = ?', [$user->email])->fetchColumn();
        if (!is_string($principalId)) {
            throw new \RuntimeException(sprintf('identity has no user record of %s: sign the user in first.', $user->username()));
        }

        return $principalId;
    }

    /**
     * @param list<string> $parameters
     */
    public static function run(\PDO $database, string $sql, array $parameters): \PDOStatement
    {
        $statement = $database->prepare($sql);
        if (false === $statement || !$statement->execute($parameters)) {
            throw new \RuntimeException(sprintf('identity refused %s', $sql));
        }

        return $statement;
    }

    /**
     * @param array{user: string, relation: string, object: string} $tuple
     */
    public static function writeTuple(array $tuple): void
    {
        self::write(['writes' => ['tuple_keys' => [$tuple], 'on_duplicate' => 'ignore']], $tuple);
    }

    /**
     * @param array{user: string, relation: string, object: string} $tuple
     */
    public static function deleteTuple(array $tuple): void
    {
        self::write(['deletes' => ['tuple_keys' => [$tuple], 'on_missing' => 'ignore']], $tuple);
    }

    /**
     * The RFC 4122 form of a ULID, in which a column of identity holds it.
     */
    public static function uuid(string $ulid): string
    {
        if (1 !== preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $ulid)) {
            throw new \InvalidArgumentException(sprintf('%s is no ULID in canonical form.', $ulid));
        }
        $bits = '';
        foreach (str_split($ulid) as $character) {
            $bits .= str_pad(decbin((int) strpos(self::CROCKFORD, $character)), 5, '0', STR_PAD_LEFT);
        }
        $hex = implode('', array_map(static fn(string $nibble): string => dechex((int) bindec($nibble)), str_split(substr($bits, 2), 4)));

        return self::format($hex);
    }

    /**
     * A new ULID in the RFC 4122 form.
     */
    public static function newId(): string
    {
        return self::format(bin2hex(substr(pack('J', (int) (microtime(true) * 1000)), 2) . random_bytes(10)));
    }

    /**
     * @param array<string, mixed>                                   $change
     * @param array{user: string, relation: string, object: string} $tuple
     */
    private static function write(array $change, array $tuple): void
    {
        $curl = curl_init(sprintf('%s/stores/%s/write', rtrim(Environment::get('OPENFGA_API_URL'), '/'), Environment::get('OPENFGA_STORE_ID')));
        if (false === $curl) {
            throw new \RuntimeException('cURL cannot start a request of OpenFGA.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['authorization_model_id' => Environment::get('OPENFGA_MODEL_ID'), ...$change], JSON_THROW_ON_ERROR),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
        ]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (200 !== $status) {
            throw new \RuntimeException(sprintf('OpenFGA answered the change of %s with %d: %s', json_encode($tuple, JSON_THROW_ON_ERROR), $status, is_string($body) ? $body : curl_error($curl)));
        }
    }

    private static function format(string $hex): string
    {
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }
}
