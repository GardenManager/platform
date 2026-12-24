<?php

declare(strict_types=1);

// The worker script of WorkerExitTest, which handles requests as the FrankenPHP runner of symfony/runtime does.

use GardenManager\Platform\Observability\Tests\Fixture\Worker\ExitingKernel;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpFoundation\Request;

require __DIR__ . '/../../../vendor/autoload.php';

ini_set('display_errors', '0');
ErrorHandler::register();
$kernel = new ExitingKernel('prod', false);
$handler = static function () use ($kernel): void {
    $request = Request::createFromGlobals();
    $response = $kernel->handle($request);
    try {
        $response->send();
    } finally {
        $kernel->terminate($request, $response);
    }
};
$requests = 0;
while (frankenphp_handle_request($handler) && ++$requests < 3) {
}
