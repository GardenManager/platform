<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Attribute\HandlesApiFailures;
use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\RateLimit\RateLimitExceeded;
use GardenManager\Web\Error\Application\Query\ExceptionPage;
use GardenManager\Web\Error\Infrastructure\Presentation\ErrorTexts;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\ErrorHandler\ErrorRenderer\ErrorRendererInterface;
use Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Throwable;
use Twig\Environment;

/**
 * The answer of web to an exception, which Symfony's error controller sends with its status: the error page, inside
 * the app shell for a signed-in user and in a minimal layout otherwise; the error inside the Turbo Frame that the
 * request loads; or an error toast as a Turbo Stream to a Live Component, and to a submission of Turbo whose page
 * stays. A page of 403, of 404 and of 429 has texts of its own; any other status is a failure the user can only retry, and
 * from 500 on, a traced request shows its trace id as the reference the user can quote. With $exceptionPage, as in
 * development, an exception that is no HTTP exception shows Symfony's exception page instead.
 */
#[AsDecorator('error_renderer.html', priority: -16)]
#[HandlesApiFailures(reason: 'Falls back to a simpler error page when rendering one fails, whatever the failure.')]
final readonly class ErrorPageRenderer implements ErrorRendererInterface
{
    public const string SHELL_LAYOUT = 'shell/layout.html.twig';
    public const string MINIMAL_LAYOUT = 'error/layout.html.twig';

    public function __construct(
        #[AutowireDecorated]
        private ErrorRendererInterface $inner,
        private Environment $twig,
        private RequestStack $requests,
        private TokenStorageInterface $tokens,
        private TraceContext $trace,
        private LoggerInterface $logger,
        #[Autowire(param: 'error.exception_page')]
        private bool $exceptionPage,
    ) {}

    public function render(Throwable $exception): FlattenException
    {
        $request = $this->requests->getMainRequest();
        if ($this->exceptionPage && !$exception instanceof HttpExceptionInterface) {
            if (null !== $request) {
                ExceptionPage::mark($request);
            }

            return $this->inner->render($exception);
        }
        $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500;
        $traceId = $status >= 500 ? $this->trace->traceParent()?->traceId : null;
        $error = [
            'status' => $status,
            'title' => ErrorTexts::title($status),
            'message' => match (true) {
                $exception instanceof PresentedApiFailure => $exception->text,
                $exception instanceof RateLimitExceeded => ErrorTexts::wait($exception->seconds),
                default => null,
            } ?? ErrorTexts::description($status),
            'trace_id' => $traceId,
        ];

        try {
            if (null !== $request && (TurboRequest::isLive($request) || self::isToast($exception, $request))) {
                return self::answer($exception, 'text/vnd.turbo-stream.html', $this->twig->render('shell/_toast.stream.html.twig', [
                    'type' => 'error',
                    'message' => $error['message'],
                    'description' => null === $traceId ? null : ErrorTexts::reference($traceId),
                ]));
            }
            $frame = null === $request ? null : TurboRequest::frame($request);
            if (null !== $frame) {
                return self::answer($exception, 'text/html', $this->twig->render('error/frame.html.twig', [...$error, 'frame' => $frame]));
            }

            return self::answer($exception, 'text/html', $this->page($error));
        } catch (Throwable $failure) {
            $this->logger->error('The error page could not be rendered; Symfony renders its own: {message}', ['message' => $failure->getMessage(), 'exception' => $failure]);

            return new HtmlErrorRenderer(false)->render($exception);
        }
    }

    private static function isToast(Throwable $exception, Request $request): bool
    {
        return $exception instanceof PresentedApiFailure ? $exception->toast : $exception instanceof RateLimitExceeded && TurboRequest::keepsPage($request);
    }

    /**
     * The page in the app shell when a user is signed in, else, or when the shell fails, in the minimal layout.
     *
     * @param array{status: int, title: TranslatableInterface, message: TranslatableInterface, trace_id: string|null} $error
     */
    private function page(array $error): string
    {
        if (null !== $this->tokens->getToken()?->getUser()) {
            try {
                return $this->twig->render('error/page.html.twig', [...$error, 'layout' => self::SHELL_LAYOUT]);
            } catch (Throwable $failure) {
                $this->logger->warning('The error page could not be rendered in the app shell; it is rendered without: {message}', ['message' => $failure->getMessage(), 'exception' => $failure]);
            }
        }

        return $this->twig->render('error/page.html.twig', [...$error, 'layout' => self::MINIMAL_LAYOUT]);
    }

    private static function answer(Throwable $exception, string $contentType, string $content): FlattenException
    {
        $headers = ['Content-Type' => $contentType . '; charset=UTF-8'];
        if ($exception instanceof RateLimitExceeded) {
            // The URL may hold the token of an invitation or the code of a login, which no handler moved out of it.
            $headers += ['Referrer-Policy' => 'no-referrer', 'Cache-Control' => 'no-store'];
        }

        return FlattenException::createFromThrowable($exception, null, $headers)
            ->setAsString($content);
    }
}
