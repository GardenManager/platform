<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Integration\Authentication\Infrastructure\TokenStore;

use GardenManager\Web\Authentication\Infrastructure\TokenStore\RetryWithRefreshedToken;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\SessionTokens;
use GardenManager\Web\Authentication\Infrastructure\TokenStore\TokenStore;
use GardenManager\Web\Tests\Fixture\ExpiresTokens;
use GardenManager\Web\Tests\Fixture\SignsIn;
use GardenManager\Web\Tests\Fixture\StubIdentityApi;
use GardenManager\Web\Tests\Fixture\StubOidcProvider;
use GardenManager\Web\Tests\Fixture\Valkey;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Requests of one session whose access token expired, each in a process with a kernel of its own, against a provider
 * that rotates the refresh token and refuses one that was used before.
 */
#[CoversClass(SessionTokens::class)]
#[CoversClass(RetryWithRefreshedToken::class)]
final class ConcurrentRefreshTest extends WebTestCase
{
    use ExpiresTokens;
    use SignsIn;

    private const string SUBJECT = '3f8e5d2c-7b1a-4c9e-a6d4-0b2e1f9c8a77';
    private const string PRINCIPAL_ID = 'cec7633c-828d-5577-8a4a-bbc0cc5aacfe';
    private const int REQUESTS = 8;

    public function testParallelRequestsRefreshTheTokensOnceAndNoneFails(): void
    {
        $browser = self::createClient();
        StubOidcProvider::start(self::SUBJECT, 'Alice Example');
        StubIdentityApi::start(self::PRINCIPAL_ID, 'Alice Example');
        self::signIn($browser);
        $sessionId = $browser->getRequest()->getSession()->getId();
        $expired = self::expireAccessToken($sessionId);

        $answers = $this->race($sessionId, '/t/' . StubIdentityApi::TENANT_ID);

        self::assertSame(array_fill(0, self::REQUESTS, 200), array_column($answers, 'status'));
        self::assertLessThan(min(array_column($answers, 'finished')), max(array_column($answers, 'started')), 'the requests did not overlap');
        self::assertSame(1, StubOidcProvider::acceptedRefreshes());
        self::assertSame(0, StubOidcProvider::reusedRefreshTokens());

        $tokens = self::service(TokenStore::class)->load($sessionId);
        self::assertNotNull($tokens);
        self::assertNotSame($expired->accessToken, $tokens->accessToken);
        self::assertNotSame($expired->refreshToken, $tokens->refreshToken);
        $calls = array_merge(...array_column($answers, 'calls'));
        self::assertSame(['Bearer ' . $tokens->accessToken], array_values(array_unique(array_column($calls, 'authorization'))));
        self::assertCount(1, array_keys(array_column($calls, 'url'), StubIdentityApi::SESSION, true), 'one login hook follows the refresh');

        $log = implode('', array_column($answers, 'log'));
        self::assertNotSame('', $log);
        foreach ([$expired->accessToken, $expired->refreshToken, $tokens->accessToken, $tokens->refreshToken, $tokens->idToken, $sessionId] as $secret) {
            self::assertStringNotContainsString((string) $secret, $log);
        }
    }

    /**
     * @return non-empty-list<array{status: int, started: float, finished: float, calls: list<array{url: string, authorization: string|null}>, log: string}>
     */
    private function race(string $sessionId, string $path): array
    {
        $valkey = Valkey::connect();
        $barrier = 'web-test:barrier:' . bin2hex(random_bytes(8));
        $environment = ['APP_ENV' => 'test', 'SHELL_VERBOSITY' => '-1'] + getenv();
        $callers = [];
        try {
            for ($i = 0; $i < self::REQUESTS; ++$i) {
                $process = proc_open([PHP_BINARY, dirname(__DIR__, 4) . '/Fixture/concurrent-request.php', $sessionId, $path, $barrier, self::SUBJECT, self::PRINCIPAL_ID], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
                if (!is_resource($process) || !is_resource($pipes[1] ?? null) || !is_resource($pipes[2] ?? null)) {
                    throw new RuntimeException('A request did not start.');
                }
                $callers[] = [$process, $pipes[1], $pipes[2]];
            }
            $deadline = time() + 60;
            while (self::REQUESTS !== Valkey::count($barrier . ':waiting') && time() < $deadline) {
                usleep(10_000);
            }
            $valkey->set($barrier . ':open', '1', ['EX' => 60]);

            $answers = [];
            foreach ($callers as [$process, $stdout, $stderr]) {
                $output = (string) stream_get_contents($stdout);
                $errors = (string) stream_get_contents($stderr);
                proc_close($process);
                $answer = json_decode($output, true);
                self::assertIsArray($answer, $output . $errors);
                $answers[] = $answer;
            }
        } finally {
            $valkey->del($barrier . ':waiting', $barrier . ':open');
        }

        /** @var non-empty-list<array{status: int, started: float, finished: float, calls: list<array{url: string, authorization: string|null}>, log: string}> $answers */
        return $answers;
    }
}
