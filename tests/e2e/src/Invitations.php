<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Invitations to a tenant through the API of identity, for the tests that are not about the screens of web, and their
 * emails in Mailpit. It needs identity-relay, Kafka and notification-consumer of the local stack.
 */
final class Invitations
{
    /**
     * Invites the address and returns the id of the invitation.
     */
    public static function send(string $accessToken, string $tenantId, string $email): string
    {
        $invitation = self::call($accessToken, $tenantId, '', ['email' => $email]);

        return is_string($invitation['id'] ?? null) ? $invitation['id'] : throw new \RuntimeException('identity answered an invitation without an id');
    }

    public static function revoke(string $accessToken, string $tenantId, string $invitationId): void
    {
        self::call($accessToken, $tenantId, '/' . $invitationId . '/revoke');
    }

    /**
     * Moves the expiry of the invitation into the past, as the app role of identity inside the tenant.
     */
    public static function expire(string $tenantId, string $invitationId): void
    {
        $database = IdentityStore::database();
        $database->beginTransaction();
        IdentityStore::run($database, "SELECT set_config('app.tenant_id', ?, true)", [IdentityStore::uuid($tenantId)]);
        IdentityStore::run($database, "UPDATE invitation SET expires_at = now() - interval '1 second' WHERE id = ?", [IdentityStore::uuid($invitationId)]);
        $database->commit();
    }

    /**
     * Waits for the email to the address, or for that many of them, and returns the link of the latest.
     */
    public static function linkTo(string $email, int $emails = 1): string
    {
        $id = Arrival::await(
            static fn(): ?string => ($messages = self::emailsTo($email)) !== [] && count($messages) >= $emails ? $messages[0] : null,
            static fn(int $seconds): string => sprintf('Fewer than %d emails to %s reached Mailpit within %d s.', $emails, $email, $seconds),
        );

        return self::link($id);
    }

    /**
     * The link in the email.
     */
    private static function link(string $id): string
    {
        $text = self::mail('/api/v1/message/' . $id)['Text'] ?? null;
        if (!is_string($text) || 1 !== preg_match('#^' . preg_quote(Environment::app('/invitation?token='), '#') . '[A-Za-z0-9_-]{43}(?=\r?$)#m', $text, $link)) {
            throw new \RuntimeException(sprintf('the email %s has no link of an invitation', $id));
        }

        return $link[0];
    }

    /**
     * Waits for the email whose link the invitation takes, the one that was asked for last, and returns its link.
     */
    public static function linkInForce(string $tenantId, string $email): string
    {
        $database = IdentityStore::database();
        $database->beginTransaction();
        IdentityStore::run($database, "SELECT set_config('app.tenant_id', ?, true)", [IdentityStore::uuid($tenantId)]);
        $hash = IdentityStore::run($database, 'SELECT token_hash FROM invitation WHERE email = ?', [$email])->fetchColumn();
        $database->commit();

        return Arrival::await(
            static fn(): ?string => array_find(array_map(self::link(...), self::emailsTo($email)), static fn(string $link): bool => hash('sha256', explode('?token=', $link)[1] ?? '') === $hash),
            static fn(int $seconds): string => sprintf('The email with the present link of the invitation of %s did not reach Mailpit within %d s.', $email, $seconds),
        );
    }

    /**
     * @return list<string> the ids of the emails to the address in Mailpit, the latest first
     */
    public static function emailsTo(string $email): array
    {
        $messages = self::mail('/api/v1/search?' . http_build_query(['query' => sprintf('to:"%s"', $email)]))['messages'] ?? null;

        return array_values(array_filter(array_map(static fn(mixed $message): mixed => is_array($message) ? $message['ID'] ?? null : null, is_array($messages) ? $messages : []), is_string(...)));
    }

    /**
     * @param array<string, string>|null $json
     *
     * @return array<array-key, mixed>
     */
    private static function call(string $accessToken, string $tenantId, string $path, ?array $json = null): array
    {
        return Http::json(
            'POST',
            sprintf('%s/v1/tenants/%s/invitations%s', rtrim(Environment::get('IDENTITY_API_URL'), '/'), $tenantId, $path),
            ['Authorization: Bearer ' . $accessToken, 'Content-Type: application/json', 'Idempotency-Key: ' . bin2hex(random_bytes(16))],
            null === $json ? '' : json_encode($json, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function mail(string $path): array
    {
        return Http::json('GET', rtrim(Environment::get('MAIL_URL'), '/') . $path);
    }
}
