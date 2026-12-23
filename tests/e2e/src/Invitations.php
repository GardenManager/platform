<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Invitations to a tenant through the API of identity, which web has no screen for, and their links from Mailpit. It
 * needs identity-relay, Kafka and notification-consumer of the local stack.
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
     * Waits for the email to the address and returns its link.
     */
    public static function linkTo(string $email): string
    {
        $id = Arrival::await(static function () use ($email): ?string {
            $messages = self::mail('/api/v1/search?' . http_build_query(['query' => sprintf('to:"%s"', $email)]))['messages'] ?? null;
            $message = is_array($messages) ? $messages[0] ?? null : null;

            return is_array($message) && is_string($message['ID'] ?? null) ? $message['ID'] : null;
        }, static fn(int $seconds): string => sprintf('No email to %s reached Mailpit within %d s.', $email, $seconds));
        $text = self::mail('/api/v1/message/' . $id)['Text'] ?? null;
        if (!is_string($text) || 1 !== preg_match('#^' . preg_quote(Environment::app('/invitation?token='), '#') . '[A-Za-z0-9_-]{43}(?=\r?$)#m', $text, $link)) {
            throw new \RuntimeException(sprintf('the email to %s has no link of an invitation', $email));
        }

        return $link[0];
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
