<?php

declare(strict_types=1);

namespace GardenManager\Web\Tests\Unit\Error\Infrastructure\Http;

use GardenManager\Platform\Observability\Trace\TraceContext;
use GardenManager\Platform\Observability\Trace\TraceParent;
use GardenManager\Web\Error\Application\Query\ExceptionPage;
use GardenManager\Web\Error\Infrastructure\Http\ErrorPageRenderer;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\ErrorHandler\ErrorRenderer\ErrorRendererInterface;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Throwable;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[CoversClass(ErrorPageRenderer::class)]
#[CoversClass(ExceptionPage::class)]
final class ErrorPageRendererTest extends TestCase
{
    /** @var list<string> the levels of the records of the logger */
    private array $levels = [];

    private Request $request;

    protected function setUp(): void
    {
        $this->request = new Request();
    }

    public function testWithTheExceptionPageOnlyAnExceptionThatIsNoHttpExceptionShowsIt(): void
    {
        $renderer = $this->renderer(['error/page.html.twig' => 'web {{ status }}'], exceptionPage: true);

        self::assertSame('web 404', $renderer->render(new NotFoundHttpException())->getAsString());
        self::assertFalse(ExceptionPage::answers($this->request));
        self::assertSame('Symfony', $renderer->render(new LogicException('A bug.'))->getAsString());
        self::assertTrue(ExceptionPage::answers($this->request));
    }

    public function testWithoutTheExceptionPageEveryExceptionShowsTheErrorPage(): void
    {
        $renderer = $this->renderer(['error/page.html.twig' => 'web {{ status }} {{ trace_id }}'], exceptionPage: false);

        $page = $renderer->render(new LogicException('A bug.'));

        self::assertSame(500, $page->getStatusCode());
        self::assertSame('web 500 4bf92f3577b34da6a3ce929d0e0e4736', $page->getAsString());
        self::assertSame('text/html; charset=UTF-8', $page->getHeaders()['Content-Type'] ?? null);
    }

    public function testWhenNoErrorPageCanBeRenderedSymfonyRendersItsOwnWithTheSameStatus(): void
    {
        $renderer = $this->renderer([], exceptionPage: false);

        $page = $renderer->render(new NotFoundHttpException('No page at "GET /gardens".'));

        self::assertSame(404, $page->getStatusCode());
        self::assertStringContainsString('404 Not Found', $page->getAsString());
        self::assertStringNotContainsString('/gardens', $page->getAsString());
        self::assertSame(['error'], $this->levels);
    }

    /**
     * @param array<string, string> $templates
     */
    private function renderer(array $templates, bool $exceptionPage): ErrorPageRenderer
    {
        $levels = &$this->levels;

        return new ErrorPageRenderer(
            new class implements ErrorRendererInterface {
                public function render(Throwable $exception): FlattenException
                {
                    return FlattenException::createFromThrowable($exception)->setAsString('Symfony');
                }
            },
            new Environment(new ArrayLoader($templates)),
            new RequestStack([$this->request]),
            new TokenStorage(),
            new class implements TraceContext {
                public function traceParent(): TraceParent
                {
                    return new TraceParent('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7', TraceParent::SAMPLED);
                }

                public function traceState(): ?string
                {
                    return null;
                }
            },
            new class ($levels) extends AbstractLogger {
                /**
                 * @param list<string> $levels
                 */
                public function __construct(
                    private array &$levels,
                ) {}

                public function log(mixed $level, string|Stringable $message, array $context = []): void
                {
                    $this->levels[] = is_string($level) ? $level : '?';
                }
            },
            $exceptionPage,
        );
    }
}
