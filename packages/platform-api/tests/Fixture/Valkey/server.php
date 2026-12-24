<?php

declare(strict_types=1);

// The process of StandInValkey: php server.php <port>. It answers GET with the number of the connection that asks, and
// any other command with OK.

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
        $number = (string) ($clients[get_resource_id($socket)]['number'] ?? 0);
        fwrite($socket, str_contains($command, "\r\nGET\r\n") ? sprintf("$%d\r\n%s\r\n", strlen($number), $number) : "+OK\r\n");
    }
} while (false !== $ready);
