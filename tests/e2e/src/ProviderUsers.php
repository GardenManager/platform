<?php

declare(strict_types=1);

namespace GardenManager\E2e;

/**
 * Creates and deletes users of the OIDC provider through Authentik's API, with PROVIDER_API_TOKEN, a token allowed to
 * manage users. Like ProviderLogin, it is provider-specific.
 */
final class ProviderUsers
{
    /**
     * A user whose email the provider calls verified, unless $verified is false.
     */
    public static function create(string $displayName, bool $verified = true): NewUser
    {
        $username = 'e2e-' . bin2hex(random_bytes(6));
        $password = 'E2e-' . bin2hex(random_bytes(12));
        $email = $username . '@example.com';
        $user = self::call('POST', '/api/v3/core/users/', [
            'username' => $username,
            'name' => $displayName,
            'email' => $email,
            'type' => 'internal',
            'is_active' => true,
            'path' => 'users/e2e',
            'attributes' => $verified ? new \stdClass() : ['email_verified' => false],
        ]);
        $id = $user['pk'] ?? null;
        if (!is_int($id) && !is_string($id)) {
            throw new \RuntimeException(sprintf('the provider created %s without a pk', $username));
        }
        self::call('POST', sprintf('/api/v3/core/users/%s/set_password/', $id), ['password' => $password]);

        return new NewUser((string) $id, $username, $displayName, $password, $email);
    }

    public static function delete(NewUser $user): void
    {
        self::call('DELETE', sprintf('/api/v3/core/users/%s/', $user->id));
    }

    /**
     * @param non-empty-string          $method
     * @param array<string, mixed>|null $json
     *
     * @return array<array-key, mixed>
     */
    private static function call(string $method, string $path, ?array $json = null): array
    {
        $curl = curl_init(Environment::provider($path));
        if (false === $curl) {
            throw new \RuntimeException('curl_init() failed');
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . Environment::get('PROVIDER_API_TOKEN'), 'Accept: application/json', 'Content-Type: application/json'],
        ]);
        if (null !== $json) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!is_string($body) || $status < 200 || $status >= 300) {
            throw new \RuntimeException(sprintf('%s %s answered %d: %s', $method, $path, $status, is_string($body) ? $body : curl_error($curl)));
        }
        $data = '' === $body ? [] : json_decode($body, true, flags: JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }
}
