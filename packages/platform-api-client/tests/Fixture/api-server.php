<?php

declare(strict_types=1);

// The service API of RealTransportTest, as the router script of PHP's built-in web server.

$path = parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
$received = [
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'accept' => $_SERVER['HTTP_ACCEPT'] ?? null,
];

$answer = static function (int $status, string $contentType, string $body): void {
    http_response_code($status);
    header('Content-Type: ' . $contentType);
    echo $body;
};

switch ($path) {
    case '/api/v1/echo':
        $answer(200, 'application/json', json_encode($received, JSON_THROW_ON_ERROR));
        break;
    case '/api/v1/missing':
        $answer(404, 'application/problem+json', '{"type":"user-not-found","title":"User not found","status":404,"detail":"No record."}');
        break;
    case '/api/v1/refused':
        header('WWW-Authenticate: Bearer error="invalid_token"');
        $answer(401, 'application/problem+json', '{"type":"unauthenticated","title":"Unauthenticated","status":401,"detail":"The access token is not valid."}');
        break;
    case '/api/v1/broken':
        $answer(500, 'text/html', '<html><body>Internal Server Error</body></html>');
        break;
    case '/api/v1/slow':
        sleep(1);
        $answer(200, 'application/json', '{}');
        break;
    default:
        $answer(404, 'text/plain', 'Not found');
}
