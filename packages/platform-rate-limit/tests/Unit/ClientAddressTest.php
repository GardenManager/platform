<?php

declare(strict_types=1);

namespace GardenManager\Platform\RateLimit\Tests\Unit;

use GardenManager\Platform\RateLimit\ClientAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(ClientAddress::class)]
final class ClientAddressTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'IPv4' => ['203.0.113.7', '203.0.113.7'];
        yield 'IPv6, by its network' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '2001:db8:1:2::'];
        yield 'IPv4 in IPv6' => ['::ffff:203.0.113.7', '::ffff:203.0.113.7'];
        yield 'none' => ['', 'unknown'];
    }

    #[DataProvider('addresses')]
    public function testNamesTheClient(string $address, string $expected): void
    {
        self::assertSame($expected, ClientAddress::of(Request::create('/', server: ['REMOTE_ADDR' => $address])));
    }
}
