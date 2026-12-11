<?php

declare(strict_types=1);

namespace GardenManager\Platform\ApiClient\Tests\Integration;

use GardenManager\Platform\ApiClient\AccessTokenSource;
use GardenManager\Platform\ApiClient\ApiClient;
use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiNotFound;
use GardenManager\Platform\ApiClient\Exception\ApiTransportFailed;
use GardenManager\Platform\ApiClient\Exception\ApiUnauthenticated;
use GardenManager\Platform\ApiClient\Http\BearerTokenHttpClient;
use GardenManager\Platform\ApiClient\Tests\Fixture\RecordingLogger;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\HttpClient\CurlHttpClient;
use Symfony\Component\HttpClient\ScopingHttpClient;

/**
 * The client over a real cURL transport, which logs its requests, against PHP's built-in web server.
 */
#[CoversClass(ApiClient::class)]
#[CoversClass(BearerTokenHttpClient::class)]
#[CoversClass(ApiTransportFailed::class)]
final class RealTransportTest extends TestCase
{
    private const string TOKEN = 'eyJhbGciOiJSUzI1NiIsImtpZCI6InN0dWIifQ.eyJzdWIiOiJhbGljZSIsInNjb3BlIjoib3BlbmlkIn0.c2lnbmF0dXJlLW9mLXRoZS1yZWFsLXRyYW5zcG9ydC10ZXN0';

    /** @var resource|null */
    private static $server;
    private static string $baseUri = '';

    private RecordingLogger $logger;
    private ApiClient $client;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = false === $socket ? false : stream_socket_get_name($socket, false);
        if (false === $socket || false === $address || 1 !== preg_match('/:(\d+)$/', $address, $port)) {
            throw new LogicException('No free port for the web server.');
        }
        fclose($socket);
        $process = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/../Fixture/api-server.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4']);
        if (false === $process) {
            throw new LogicException('The web server did not start.');
        }
        self::$server = $process;
        self::$baseUri = sprintf('http://%s/api/', $address);
        $deadline = microtime(true) + 5;
        do {
            $connection = @fsockopen('127.0.0.1', (int) $port[1], timeout: 0.1);
            if (false !== $connection) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new LogicException(sprintf('The web server does not answer at %s.', $address));
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $transport = new CurlHttpClient(['timeout' => 0.3, 'max_duration' => 0.5]);
        $transport->setLogger($this->logger);
        $token = new readonly class (self::TOKEN) implements AccessTokenSource {
            public function __construct(private string $token) {}

            public function accessToken(): string
            {
                return $this->token;
            }
        };
        $this->client = new ApiClient(new BearerTokenHttpClient(ScopingHttpClient::forBaseUri($transport, self::$baseUri), $token));
    }

    public function testTheTokenReachesTheApiAndNoLogLineAtAnyLevel(): void
    {
        $answer = $this->client->request('GET', 'v1/echo');
        $this->failure('v1/missing');
        $this->failure('v1/refused');
        $this->failure('v1/broken');
        $this->failure('v1/slow');

        self::assertSame(['authorization' => 'Bearer ' . self::TOKEN, 'accept' => 'application/json, application/problem+json'], $answer);
        $levels = array_column($this->logger->records, 'level');
        self::assertContains(LogLevel::INFO, $levels, 'the transport logged no request');
        self::assertStringNotContainsString(self::TOKEN, $this->logger->dump());
        self::assertStringNotContainsString('Bearer', $this->logger->dump());
    }

    public function testAProblemOfTheApiIsItsTypedException(): void
    {
        $missing = $this->failure('v1/missing');
        $refused = $this->failure('v1/refused');

        self::assertInstanceOf(ApiNotFound::class, $missing);
        self::assertSame('user-not-found', $missing->type());
        self::assertSame('GET ' . self::$baseUri . 'v1/missing answered 404 user-not-found: No record.', $missing->getMessage());
        self::assertInstanceOf(ApiUnauthenticated::class, $refused);
        self::assertSame('The access token is not valid.', $refused->detail());
    }

    public function testAnErrorPageAndATimeoutAreTransportFailures(): void
    {
        $broken = $this->failure('v1/broken');
        $slow = $this->failure('v1/slow');

        self::assertInstanceOf(ApiTransportFailed::class, $broken);
        self::assertSame(500, $broken->status);
        self::assertInstanceOf(ApiTransportFailed::class, $slow);
        self::assertNull($slow->status);
        self::assertStringContainsStringIgnoringCase('timeout', $slow->getMessage());
        self::assertStringNotContainsString(self::TOKEN, $slow->getMessage() . $broken->getMessage());
    }

    private function failure(string $url): ApiException
    {
        try {
            $this->client->request('GET', $url);
        } catch (ApiException $exception) {
            $this->logger->error('The call failed: {message}', ['message' => $exception->getMessage(), 'exception' => $exception]);

            return $exception;
        }
        self::fail(sprintf('GET %s succeeded.', $url));
    }
}
