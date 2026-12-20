<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\Exception\OpenFgaUnavailable;
use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\Tests\Fixture\TestOpenFga;
use GardenManager\Platform\Authz\TupleKey;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * An OpenFGA that cannot be reached fails every call with OpenFgaUnavailable within the timeout, over a real socket.
 */
#[CoversClass(OpenFgaClient::class)]
#[CoversClass(OpenFgaUnavailable::class)]
final class UnavailableOpenFgaTest extends TestCase
{
    private const string STORE = '01KAAAAAAAAAAAAAAAAAAAAAAA';
    private const string MODEL = '01KBBBBBBBBBBBBBBBBBBBBBBB';

    public function testAnAddressThatRefusesTheConnectionIsUnavailableAtOnce(): void
    {
        $socket = $this->listen();
        $address = $this->address($socket);
        fclose($socket);

        $failure = $this->failure(new OpenFgaSettings('http://' . $address, self::STORE, self::MODEL, 2.0), $elapsed);

        self::assertFalse($failure->timedOut);
        self::assertLessThan(0.5, $elapsed);
    }

    public function testAnOpenFgaThatDoesNotAnswerTimesOutWithinTheTimeout(): void
    {
        $socket = $this->listen();

        $failure = $this->failure(new OpenFgaSettings('http://' . $this->address($socket), self::STORE, self::MODEL, 0.3), $elapsed);

        self::assertTrue($failure->timedOut);
        // cURL counts an interval that crosses a whole second up to 1 ms too long, so it may end the timeout that early.
        self::assertGreaterThanOrEqual(0.295, $elapsed);
        self::assertLessThan(0.8, $elapsed);
        fclose($socket);
    }

    public function testAHostThatDoesNotResolveIsUnavailable(): void
    {
        $failure = $this->failure(new OpenFgaSettings('http://openfga.invalid:8080', self::STORE, self::MODEL, 2.0), $elapsed);

        self::assertFalse($failure->timedOut);
        self::assertNull($failure->status);
    }

    private function failure(OpenFgaSettings $settings, ?float &$elapsed): OpenFgaUnavailable
    {
        $started = hrtime(true);
        try {
            TestOpenFga::client($settings)->check(new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1'));
        } catch (OpenFgaUnavailable $failure) {
            $elapsed = (hrtime(true) - $started) / 1e9;

            return $failure;
        }

        self::fail('A check of an OpenFGA that cannot be reached passed.');
    }

    /**
     * @return resource a listening socket that accepts no connection
     */
    private function listen()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');

        return false !== $socket ? $socket : throw new LogicException('No socket to listen on.');
    }

    /**
     * @param resource $socket
     */
    private function address($socket): string
    {
        $address = stream_socket_get_name($socket, false);

        return false !== $address ? $address : throw new LogicException('The socket has no address.');
    }
}
