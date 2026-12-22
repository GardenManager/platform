<?php

declare(strict_types=1);

namespace GardenManager\Identity\Tenancy\Domain\ValueObject;

use SensitiveParameter;

/**
 * The secret of an invitation link: whoever presents it may accept the invitation. Only its hash is stored, and nothing
 * but reveal() shows it.
 */
final readonly class InvitationToken
{
    private const int BYTES = 32;

    private function __construct(#[SensitiveParameter] private string $token) {}

    public static function generate(): self
    {
        return new self(rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '='));
    }

    /**
     * The token that someone presents, whatever it is: one that no invitation has finds none.
     */
    public static function presented(#[SensitiveParameter] string $token): self
    {
        return new self($token);
    }

    /**
     * The token itself, for the link only.
     */
    public function reveal(): string
    {
        return $this->token;
    }

    /**
     * SHA-256 in lowercase hexadecimal digits; the token has 256 random bits, so its hash needs no salt.
     */
    public function hash(): string
    {
        return hash('sha256', $this->token);
    }

    /**
     * @return array{hash: string}
     */
    public function __debugInfo(): array
    {
        return ['hash' => $this->hash()];
    }
}
