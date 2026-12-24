<?php

declare(strict_types=1);

/*
 * One of the processes of ConcurrentServiceTokenTest: request-service-token.php <client id> <run> <time>.
 * It counts itself in at the barrier of the run in Valkey, waits until the test opens it and takes an access token at the
 * given Unix time from a provider that counts its requests in Valkey. It prints the token and the times as JSON.
 */

use GardenManager\Platform\Security\Testing\StubOidcProvider;
use GardenManager\Platform\Security\Tests\Fixture\ServiceTokens;
use GardenManager\Platform\Security\Tests\Fixture\TestValkey;
use GardenManager\Platform\Security\Tests\Fixture\TokenEndpoint;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
$arguments = is_array($arguments) ? array_values(array_filter(array_slice($arguments, 1), is_string(...))) : [];
if (3 !== count($arguments)) {
    fwrite(STDERR, "usage: request-service-token.php <client id> <run> <time>\n");
    exit(2);
}
[$clientId, $run, $time] = $arguments;

$valkey = TestValkey::connection();
$endpoint = new TokenEndpoint();
$source = ServiceTokens::source($valkey, static function (string $method, string $url, array $options) use ($valkey, $endpoint, $clientId): MockResponse {
    if (StubOidcProvider::DISCOVERY_URL === $url) {
        return $endpoint($method, $url);
    }
    $number = $valkey->incr($clientId . ':requests');
    // Longer than the processes need to pass the barrier, so that all of them meet the request of the first.
    usleep(300_000);

    return TokenEndpoint::token(sprintf('token-%d', is_int($number) ? $number : 0), 300);
}, new MockClock('@' . $time), new NullLogger(), $clientId);

$valkey->incr($run . ':waiting');
$deadline = microtime(true) + 30;
while (1 !== $valkey->exists($run . ':open')) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "The barrier did not open.\n");
        exit(1);
    }
    usleep(1000);
}
$started = microtime(true);
$tokens = [$source->accessToken(), $source->accessToken()];
echo json_encode(['tokens' => $tokens, 'started' => $started, 'finished' => microtime(true)], JSON_THROW_ON_ERROR);
