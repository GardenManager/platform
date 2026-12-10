<?php

declare(strict_types=1);

// Checks PostgreSQL, Valkey and Mailpit as a service sees them, from a container of the dev base image:
//   php < check-clients.php, with DATABASE_URL, REDIS_URL, MAILER_DSN and MAILPIT_URL set.

/**
 * @return array{host: string, port: int|null, user: string, pass: string, path: string}
 */
function url(string $variable): array
{
    $value = getenv($variable);
    $parts = is_string($value) ? parse_url($value) : false;
    if (!is_array($parts) || !isset($parts['host'])) {
        throw new RuntimeException(sprintf('%s is not a URL: %s', $variable, var_export($value, true)));
    }

    return [
        'host' => $parts['host'],
        'port' => $parts['port'] ?? null,
        'user' => rawurldecode($parts['user'] ?? ''),
        'pass' => rawurldecode($parts['pass'] ?? ''),
        'path' => $parts['path'] ?? '',
    ];
}

function checkPostgres(): string
{
    $url = url('DATABASE_URL');
    $database = ltrim($url['path'], '/');
    $pdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $url['host'], $url['port'] ?? 5432, $database),
        $url['user'],
        $url['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $statement = $pdo->query(
        "SELECT current_user, current_setting('server_version'), rolsuper, rolbypassrls
        FROM pg_roles WHERE rolname = current_user",
    );
    $row = $statement === false ? false : $statement->fetch(PDO::FETCH_NUM);
    if (!is_array($row)) {
        throw new RuntimeException('the role query returned no row');
    }
    [$user, $version, $superuser, $bypassRls] = $row;
    if ($user !== $url['user'] || $superuser !== false || $bypassRls !== false) {
        throw new RuntimeException(sprintf(
            'connected as %s, superuser %s, bypassrls %s',
            var_export($user, true),
            var_export($superuser, true),
            var_export($bypassRls, true),
        ));
    }
    if (!is_string($version) || !str_starts_with($version, '19.')) {
        throw new RuntimeException(sprintf('server version %s, expected 19', var_export($version, true)));
    }

    $client = $pdo->getAttribute(PDO::ATTR_CLIENT_VERSION);

    return sprintf(
        'PDO connects to %s as %s, without superuser or bypassrls (PostgreSQL %s, libpq %s)',
        $database,
        $user,
        $version,
        is_string($client) ? $client : '?',
    );
}

function checkValkey(): string
{
    $url = url('REDIS_URL');
    $redis = new Redis();
    $redis->connect($url['host'], $url['port'] ?? 6379, 5.0);
    $answer = $redis->ping();
    if ($answer !== true) {
        throw new RuntimeException(sprintf('PING answered %s', var_export($answer, true)));
    }
    $info = $redis->info('server');
    $version = is_array($info) ? ($info['valkey_version'] ?? $info['redis_version'] ?? '?') : '?';

    return sprintf('PING to %s answers (Valkey %s)', $url['host'], is_scalar($version) ? (string) $version : '?');
}

function sendMail(string $subject): string
{
    $url = url('MAILER_DSN');
    $address = sprintf('smtp://%s:%d', $url['host'], $url['port'] ?? 25);
    $message = fopen('php://memory', 'r+');
    if ($message === false) {
        throw new RuntimeException('cannot open a memory stream');
    }
    fwrite($message, implode("\r\n", [
        'From: client-check@gm.localtest.me',
        'To: developer@gm.localtest.me',
        'Subject: ' . $subject,
        '',
        'Sent by make test-infra.',
        '',
    ]));
    rewind($message);
    $curl = curl_init($address);
    curl_setopt_array($curl, [
        CURLOPT_MAIL_FROM => '<client-check@gm.localtest.me>',
        CURLOPT_MAIL_RCPT => ['<developer@gm.localtest.me>'],
        CURLOPT_UPLOAD => true,
        CURLOPT_INFILE => $message,
        CURLOPT_TIMEOUT => 5,
    ]);
    if (curl_exec($curl) === false) {
        throw new RuntimeException(sprintf('cannot send through %s: %s', $address, curl_error($curl)));
    }

    return sprintf('SMTP to %s accepts a mail', $address);
}

function findMail(string $subject): string
{
    $base = getenv('MAILPIT_URL');
    if (!is_string($base) || $base === '') {
        throw new RuntimeException('MAILPIT_URL is not set');
    }
    $search = sprintf('%s/api/v1/search?query=%s', $base, rawurlencode(sprintf('subject:"%s"', $subject)));
    $context = stream_context_create(['http' => ['timeout' => 5]]);
    $found = [];
    $error = '';
    for ($try = 0; $try < 25 && $found === []; ++$try) {
        if ($try > 0) {
            usleep(200_000);
        }
        $body = @file_get_contents($search, false, $context);
        if ($body === false) {
            $error = sprintf('; the last request failed: %s', error_get_last()['message'] ?? '');
            continue;
        }
        $error = '';
        $answer = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $messages = is_array($answer) && is_array($answer['messages'] ?? null) ? $answer['messages'] : [];
        $found = array_filter($messages, static fn(mixed $message): bool => is_array($message) && ($message['Subject'] ?? null) === $subject);
    }
    if (count($found) !== 1) {
        throw new RuntimeException(sprintf('%d mails with the subject "%s" in %s%s', count($found), $subject, $base, $error));
    }

    return sprintf('the mail appears in the Mailpit API at %s', $base);
}

$subject = 'client-check ' . bin2hex(random_bytes(6));
$checks = [
    'PostgreSQL' => checkPostgres(...),
    'Valkey' => checkValkey(...),
    'SMTP' => static fn(): string => sendMail($subject),
    'Mailpit' => static fn(): string => findMail($subject),
];

echo "== data services seen from a service container\n";
$failures = 0;
foreach ($checks as $name => $check) {
    try {
        printf("ok    %s\n", $check());
    } catch (Throwable $exception) {
        printf("FAIL  %s: %s\n", $name, $exception->getMessage());
        ++$failures;
    }
}

if ($failures > 0) {
    printf("== %d check(s) failed\n", $failures);
    exit(1);
}
echo "== all checks passed\n";
