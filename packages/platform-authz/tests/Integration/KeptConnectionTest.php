<?php

declare(strict_types=1);

namespace GardenManager\Platform\Authz\Tests\Integration;

use GardenManager\Platform\Authz\OpenFgaClient;
use GardenManager\Platform\Authz\OpenFgaSettings;
use GardenManager\Platform\Authz\TupleKey;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * A client kept across requests, as a worker keeps it, uses one connection for its checks and reaches OpenFGA again
 * after a restart without an error, over a real cURL transport.
 */
#[CoversClass(OpenFgaClient::class)]
final class KeptConnectionTest extends TestCase
{
    private const string STORE = '01KAAAAAAAAAAAAAAAAAAAAAAA';
    private const string MODEL = '01KBBBBBBBBBBBBBBBBBBBBBBB';

    /** @var resource|null */
    private $server;
    private string $log = '';

    protected function tearDown(): void
    {
        $this->stop();
        if ('' !== $this->log) {
            @unlink($this->log);
        }
    }

    public function testTheClientKeepsItsConnectionAndOpensANewOneAfterARestart(): void
    {
        $port = $this->freePort();
        $client = new OpenFgaClient(HttpClient::create(), new OpenFgaSettings('http://127.0.0.1:' . $port, self::STORE, self::MODEL));
        $question = new TupleKey('user:alice', 'can_view_tenant', 'tenant:t1');

        $this->start($port);
        self::assertTrue($client->check($question));
        self::assertTrue($client->check($question));
        self::assertSame(1, $this->connections(), 'Both checks used one connection.');

        $this->stop();
        $this->start($port);

        self::assertTrue($client->check($question), 'The check after the restart passed without an error.');
        self::assertSame(2, $this->connections());
    }

    private function start(int $port): void
    {
        $this->log = '' !== $this->log ? $this->log : (string) tempnam(sys_get_temp_dir(), 'openfga-connections');
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Fixture/keep-alive-openfga.php', (string) $port, $this->log], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        if (false === $process) {
            throw new LogicException('The OpenFGA of the test did not start.');
        }
        $this->server = $process;
        $deadline = microtime(true) + 5;
        do {
            $connection = @fsockopen('127.0.0.1', $port, timeout: 0.1);
            if (false !== $connection) {
                fclose($connection);

                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        throw new LogicException(sprintf('The OpenFGA of the test does not answer on port %d.', $port));
    }

    private function stop(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
    }

    private function connections(): int
    {
        $lines = file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return false === $lines ? 0 : count($lines);
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = false === $socket ? false : stream_socket_get_name($socket, false);
        if (false === $socket || false === $address) {
            throw new LogicException('No free port for the OpenFGA of the test.');
        }
        fclose($socket);

        return (int) substr($address, (int) strrpos($address, ':') + 1);
    }
}
