<?php

declare(strict_types=1);

namespace GardenManager\Platform\Observability\Tests\Fixture\Worker;

use Override;
use RuntimeException;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\EventListener\DebugHandlersListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Ends its worker in the way the query parameter how names. It answers an exception with a 500 that has its message,
 * and writes the message to the log of PHP.
 */
final class ExitingKernel extends Kernel
{
    #[Override]
    public function registerBundles(): iterable // @phpstan-ignore return.deprecatedInterface
    {
        return [];
    }

    #[Override]
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register('request_stack', RequestStack::class);
            $container->register('event_dispatcher', EventDispatcher::class)
                ->addMethodCall('addSubscriber', [new Reference('debug_handlers')])
                ->addMethodCall('addListener', [KernelEvents::REQUEST, [self::class, 'answer']])
                ->addMethodCall('addListener', [KernelEvents::EXCEPTION, [self::class, 'answerException']])
                ->addMethodCall('addListener', [KernelEvents::TERMINATE, [self::class, 'terminated']]);
            $container->register('debug_handlers', DebugHandlersListener::class); // @phpstan-ignore classConstant.internalClass
            $container->register('controller_resolver', ControllerResolver::class);
            $container->register('http_kernel', HttpKernel::class)
                ->setArguments([new Reference('event_dispatcher'), new Reference('controller_resolver'), new Reference('request_stack')])
                ->setPublic(true);
        });
    }

    #[Override]
    public function boot(): void
    {
        if ('boot' === ($_GET['how'] ?? null)) {
            exit; // @phpstan-ignore workerExit.exit
        }
        parent::boot();
    }

    #[Override]
    public function getProjectDir(): string
    {
        return __DIR__;
    }

    #[Override]
    public function getCacheDir(): string
    {
        return self::directory();
    }

    #[Override]
    public function getLogDir(): string
    {
        return self::directory();
    }

    public static function answer(RequestEvent $event): void
    {
        $how = self::how($event->getRequest());
        switch ($how) {
            case 'exit':
                exit; // @phpstan-ignore workerExit.exit
            case 'exit-status':
                exit(1); // @phpstan-ignore workerExit.exit
            case 'redirect':
                header('Location: /elsewhere');
                http_response_code(302);
                exit; // @phpstan-ignore workerExit.exit
            case 'text':
                exit('The text of the exit.'); // @phpstan-ignore workerExit.exit
            case 'buffer':
                ob_start();
                echo 'A buffered text.';
                exit; // @phpstan-ignore workerExit.exit
            case 'fatal':
                ini_set('memory_limit', (string) (memory_get_usage(true) + 4_194_304));
                $event->getRequest()->attributes->set('text', str_repeat('x', 67_108_864));
                break;
            case 'own-error':
                http_response_code(503);
                echo 'An error of its own.';
                exit; // @phpstan-ignore workerExit.exit
        }
        $event->setResponse(match ($how) {
            'stream', 'unsent-stream' => new StreamedResponse(static function () use ($how): void {
                echo 'The first part.';
                if ('stream' === $how) {
                    ob_flush();
                    flush();
                }
                exit; // @phpstan-ignore workerExit.exit
            }),
            'throwing-stream' => new StreamedResponse(static function (): never {
                throw new RuntimeException('The stream failed.');
            }),
            default => new Response('An answer.'),
        });
    }

    public static function answerException(ExceptionEvent $event): void
    {
        $message = $event->getThrowable()->getMessage();
        error_log('Handled: ' . $message);
        $event->setResponse(new Response($message, 500));
    }

    public static function terminated(TerminateEvent $event): void
    {
        if ('terminate' === self::how($event->getRequest())) {
            exit; // @phpstan-ignore workerExit.exit
        }
    }

    private static function how(Request $request): string
    {
        return $request->query->getString('how');
    }

    private static function directory(): string
    {
        return sys_get_temp_dir() . '/worker-exit-' . getmypid();
    }
}
