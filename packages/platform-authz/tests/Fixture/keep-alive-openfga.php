<?php

declare(strict_types=1);

// An OpenFGA of KeptConnectionTest: php keep-alive-openfga.php <port> <log>. It answers every request with an allowed
// Check, keeps each connection open for the next request and appends a line to the log for each connection that sends
// one.

$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$port = is_string($arguments[1] ?? null) ? $arguments[1] : '0';
$log = is_string($arguments[2] ?? null) ? $arguments[2] : '/dev/null';
$server = stream_socket_server('tcp://127.0.0.1:' . $port);
if (false === $server) {
    exit(1);
}
$answer = '{"allowed":true,"resolution":""}';

while (false !== ($connection = @stream_socket_accept($server, -1))) {
    $requests = 0;
    $buffer = '';
    while (true) {
        $end = strpos($buffer, "\r\n\r\n");
        if (false === $end) {
            $chunk = fread($connection, 8192);
            if (false === $chunk || ('' === $chunk && feof($connection))) {
                break;
            }
            $buffer .= $chunk;

            continue;
        }
        $length = 1 === preg_match('/^content-length:\s*(\d+)/im', substr($buffer, 0, $end), $match) ? (int) $match[1] : 0;
        if (strlen($buffer) < $end + 4 + $length) {
            $chunk = fread($connection, 8192);
            if (false === $chunk || ('' === $chunk && feof($connection))) {
                break;
            }
            $buffer .= $chunk;

            continue;
        }
        $buffer = substr($buffer, $end + 4 + $length);
        if (0 === $requests++) {
            file_put_contents($log, "connection\n", FILE_APPEND);
        }
        fwrite($connection, sprintf("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n%s", strlen($answer), $answer));
    }
    fclose($connection);
}
