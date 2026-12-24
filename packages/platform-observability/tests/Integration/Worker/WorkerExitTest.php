<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Integration\Worker;

use GardenManager\Platform\Observability\Worker\WorkerExit;
use GardenManager\Platform\Observability\Worker\WorkerExited;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a FrankenPHP worker with one thread answers a request that ends it.
 */
#[CoversClass(WorkerExit::class)]
#[CoversClass(WorkerExited::class)]
final class WorkerExitTest extends TestCase
{
    private const string EXITED = 'The request ended its worker with exit() or die().';

    /** @var resource|null */
    private static $server;
    private static int $port = 0;
    private static string $log = '';

    public static function setUpBeforeClass(): void
    {
        self::$log = (string) tempnam(sys_get_temp_dir(), 'worker-exit');
        self::$port = self::freePort();
        $server = proc_open(
            ['frankenphp', 'php-server', '--root', dirname(__DIR__, 2) . '/Fixture/Worker', '--listen', '127.0.0.1:' . self::$port, '--worker', dirname(__DIR__, 2) . '/Fixture/Worker/worker.php,1'],
            [['file', '/dev/null', 'r'], ['file', self::$log, 'w'], ['file', self::$log, 'a']],
            $pipes,
            null,
            ['OTEL_SDK_DISABLED' => 'true', 'XDG_CONFIG_HOME' => sys_get_temp_dir(), 'XDG_DATA_HOME' => sys_get_temp_dir()] + getenv(),
        );
        self::$server = false === $server ? throw new LogicException('FrankenPHP did not start.') : $server;
        $deadline = microtime(true) + 10;
        do {
            $connection = @fsockopen('127.0.0.1', self::$port, timeout: 0.1);
            if (false !== $connection) {
                fclose($connection);

                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        throw new LogicException('FrankenPHP does not answer: ' . file_get_contents(self::$log));
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
        @unlink(self::$log);
    }

    protected function setUp(): void
    {
        file_put_contents(self::$log, '');
    }

    #[DataProvider('unansweredExits')]
    public function testARequestThatEndsItsWorkerBeforeItsAnswerIsAnErrorOfTheApplication(string $how): void
    {
        [$status, $headers, $body] = self::get($how);

        self::assertSame([500, self::EXITED], [$status, $body]);
        self::assertStringNotContainsStringIgnoringCase('Location:', $headers);
        self::assertSame(1, self::handled());
        self::assertStringNotContainsString('Warning', (string) file_get_contents(self::$log));
        self::assertSame([200, 'An answer.'], self::answer(''));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unansweredExits(): iterable
    {
        yield 'exit' => ['exit'];
        yield 'exit with a status' => ['exit-status'];
        yield 'exit with a text' => ['text'];
        yield 'exit after a header' => ['redirect'];
        yield 'exit with an output buffer' => ['buffer'];
        yield 'exit in a streamed answer that sent nothing yet' => ['unsent-stream'];
    }

    public function testAnErrorThatTheRequestAnswersItselfStays(): void
    {
        self::assertSame([503, 'An error of its own.'], self::answer('own-error'));
        self::assertSame(1, self::handled());
    }

    public function testAnExceptionThatLeftAnEarlierRequestIsNotTakenForTheEndOfTheWorker(): void
    {
        self::startWorkerScript();
        self::get('throwing-stream');

        self::assertSame([500, self::EXITED], self::answer('text'));
        self::assertSame(1, self::handled());
    }

    public function testAnExitBeforeTheKernelBootedIsThePageOfTheErrorHandler(): void
    {
        self::startWorkerScript();

        [$status, $body] = self::answer('boot');

        self::assertSame(500, $status);
        self::assertStringContainsString('Internal Server Error', $body);
        self::assertStringNotContainsString('Warning', (string) file_get_contents(self::$log));
    }

    public function testAFatalErrorStaysTheOneOfTheErrorHandler(): void
    {
        [$status, $body] = self::answer('fatal');

        self::assertSame(500, $status);
        self::assertStringContainsString('Allowed memory size', $body);
        self::assertStringNotContainsString(self::EXITED, $body);
        self::assertSame(0, self::handled());
    }

    public function testAnExitAfterTheHeadersWereSentKeepsTheStatusAndIsHandled(): void
    {
        self::assertSame([200, 'The first part.'], self::answer('stream'));
        self::assertSame(1, self::handled());
    }

    public function testAnExitAfterTheAnswerChangesNothing(): void
    {
        self::assertSame([200, 'An answer.'], self::answer('terminate'));
        self::assertSame([200, 'An answer.'], self::answer(''));
        self::assertSame(0, self::handled());
    }

    public function testAWorkerThatEndsBetweenTwoRequestsIsNoExit(): void
    {
        for ($request = 0; $request < 7; ++$request) {
            self::assertSame([200, 'An answer.'], self::answer(''));
        }
        self::assertSame(0, self::handled());
    }

    /**
     * @return array{int, string}
     */
    private static function answer(string $how): array
    {
        [$status, , $body] = self::get($how);

        return [$status, $body];
    }

    /**
     * @return array{int, string, string} the status, the headers and the body
     */
    private static function get(string $how): array
    {
        $curl = curl_init(sprintf('http://127.0.0.1:%d/worker.php?how=%s', self::$port, $how));
        self::assertNotFalse($curl);
        curl_setopt_array($curl, [\CURLOPT_RETURNTRANSFER => true, \CURLOPT_HEADER => true, \CURLOPT_TIMEOUT => 10]);
        $answer = curl_exec($curl);
        self::assertIsString($answer, curl_error($curl));
        $size = curl_getinfo($curl, \CURLINFO_HEADER_SIZE);

        return [curl_getinfo($curl, \CURLINFO_RESPONSE_CODE), substr($answer, 0, $size), substr($answer, $size)];
    }

    /**
     * Ends the running worker script, which FrankenPHP starts again, so that the next request is its first one.
     */
    private static function startWorkerScript(): void
    {
        self::get('exit');
        file_put_contents(self::$log, '');
    }

    /**
     * How often the application handled WorkerExited since the start of the test.
     */
    private static function handled(): int
    {
        return substr_count((string) file_get_contents(self::$log), 'Handled: ' . self::EXITED);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
