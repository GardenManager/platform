<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\OidcTokens;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OidcTokens::class)]
final class OidcTokensTest extends TestCase
{
    public function testSurvivesTheRoundTripThroughAnArray(): void
    {
        $tokens = new OidcTokens('access', 'id', 'refresh', 1_800_000_000, 1_799_999_700);

        self::assertEquals($tokens, OidcTokens::fromArray($tokens->toArray()));
        self::assertEquals(new OidcTokens('access', 'id', null, null, 1_799_999_700), OidcTokens::fromArray(new OidcTokens('access', 'id', null, null, 1_799_999_700)->toArray()));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function malformed(): iterable
    {
        $valid = new OidcTokens('access', 'id', 'refresh', 1_800_000_000, 1_799_999_700)->toArray();

        yield 'without an access token' => [array_diff_key($valid, ['access_token' => true])];
        yield 'without an ID token' => [array_diff_key($valid, ['id_token' => true])];
        yield 'with an empty access token' => [['access_token' => ''] + $valid];
        yield 'with a refresh token that is not a string' => [['refresh_token' => 42] + $valid];
        yield 'without the time of the login' => [array_diff_key($valid, ['logged_in_at' => true])];
        yield 'with an expiry that is not a number' => [['access_token_expires_at' => '1800000000'] + $valid];
    }

    /**
     * @param array<mixed> $data
     */
    #[DataProvider('malformed')]
    public function testRefusesMalformedData(array $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        OidcTokens::fromArray($data);
    }

    public function testADumpShowsNoToken(): void
    {
        $dump = print_r(new OidcTokens('the-access-token', 'the-id-token', 'the-refresh-token', 1_800_000_000, 1_799_999_700), true);

        self::assertStringNotContainsString('the-', $dump);
        self::assertStringContainsString('1800000000', $dump);
    }
}
