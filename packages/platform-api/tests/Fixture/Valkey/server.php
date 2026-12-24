<?php

declare(strict_types=1);

// The process of StandInValkey: php server.php <port>. It answers GET with the number of the connection that asks, GET
// of the key "late" with that word after 1.3 s, and any other command with OK.

$arguments = $_SERVER['argv'] ?? null;
$port = is_array($arguments) ? $arguments[1] ?? null : null;
$listener = is_string($port) ? stream_socket_server('tcp://127.0.0.1:' . $port) : false;
if (false === $listener) {
    exit(1);
}
$clients = [];
$connections = 0;
do {
    $readable = [$listener, ...array_column($clients, 'socket')];
    $writable = $except = null;
    $ready = stream_select($readable, $writable, $except, null);
    foreach ($readable as $socket) {
        if ($socket === $listener) {
            $client = stream_socket_accept($listener);
            if (false !== $client) {
                $clients[get_resource_id($client)] = ['socket' => $client, 'number' => ++$connections];
            }
            continue;
        }
        $command = fread($socket, 8192);
        if (false === $command || '' === $command) {
            unset($clients[get_resource_id($socket)]);
            fclose($socket);
            continue;
        }
        if (!str_contains($command, "\r\nGET\r\n")) {
            fwrite($socket, "+OK\r\n");
            continue;
        }
        $answer = (string) ($clients[get_resource_id($socket)]['number'] ?? 0);
        if (str_contains($command, "\r\nlate\r\n")) {
            usleep(1_300_000);
            $answer = 'late';
        }
        @fwrite($socket, sprintf("$%d\r\n%s\r\n", strlen($answer), $answer));
    }
} while (false !== $ready);
