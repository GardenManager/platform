<?php

declare(strict_types=1);

// A mail server for one connection, run by ScriptedMailServer: php mail-server.php <replies as JSON>. It prints its port,
// gives the replies one after the other, whatever it is told, and closes the connection.

$arguments = $_SERVER['argv'] ?? null;
$replies = json_decode(is_array($arguments) && is_string($arguments[1] ?? null) ? $arguments[1] : '', true, flags: JSON_THROW_ON_ERROR);
$server = stream_socket_server('tcp://127.0.0.1:0');
if (!is_array($replies) || false === $server) {
    exit(1);
}
echo substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1), "\n";
$connection = stream_socket_accept($server, 10);
if (false === $connection) {
    exit(1);
}
foreach ($replies as $reply) {
    fwrite($connection, (is_string($reply) ? $reply : '') . "\r\n");
}
stream_socket_shutdown($connection, STREAM_SHUT_WR);
stream_set_timeout($connection, 10);
stream_get_contents($connection);
