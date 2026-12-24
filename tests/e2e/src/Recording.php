<?php

declare(strict_types=1);

namespace GardenManager\E2e;

use Playwright\Browser\BrowserContextInterface;
use Playwright\Console\ConsoleMessage;
use Playwright\Exception\PlaywrightException;
use Playwright\Page\PageInterface;

/**
 * A page in a browser context of its own, traced and recorded on video until finish() closes it.
 */
final readonly class Recording
{
    private function __construct(
        public PageInterface $page,
        private BrowserContextInterface $context,
        private string $videos,
        /** @var \ArrayObject<int, string> */
        private \ArrayObject $violations,
    ) {}

    /**
     * @param array<string, mixed> $options options of the browser context, such as storageState
     */
    public static function start(string $title, array $options = []): self
    {
        $videos = sprintf('%s/e2e/videos/%s', sys_get_temp_dir(), bin2hex(random_bytes(8)));
        $context = Chromium::browser()->newContext([...$options, 'recordVideo' => ['dir' => $videos]]);
        $context->tracing()->start(['title' => $title, 'screenshots' => true, 'snapshots' => true]);

        $page = $context->newPage();
        $violations = new \ArrayObject();
        $page->events()->onConsole(static function (ConsoleMessage $message) use ($violations): void {
            $violation = self::violation($message);
            if (null !== $violation) {
                $violations->append($violation);
            }
        });

        return new self($page, $context, $videos, $violations);
    }

    /**
     * Closes the context; with a directory, first leaves there what the page showed: screenshot.png, page.html,
     * console.log, trace.zip and video.webm.
     */
    public function finish(?string $artifacts): void
    {
        if (null === $artifacts) {
            $this->context->tracing()->stop();
            $this->context->close();
            self::remove($this->videos);

            return;
        }

        if (!is_dir($artifacts) && !mkdir($artifacts, 0o777, true) && !is_dir($artifacts)) {
            throw new \RuntimeException(sprintf('cannot create %s', $artifacts));
        }
        $problems = [];
        $capture = static function (string $what, callable $step) use (&$problems): void {
            try {
                $step();
            } catch (\Throwable $exception) {
                $problems[] = sprintf('%s: %s', $what, $exception->getMessage());
            }
        };
        $capture('screenshot', fn(): string => $this->page->screenshot($artifacts . '/screenshot.png', ['fullPage' => true]));
        $capture('page', fn(): int|false => file_put_contents($artifacts . '/page.html', (string) $this->page->content()));
        $capture('console', fn(): int|false => file_put_contents($artifacts . '/console.log', $this->console()));
        $capture('trace', fn() => $this->context->tracing()->stop(['path' => $artifacts . '/trace.zip']));
        $video = null;
        $capture('video', function () use (&$video): void {
            $video = $this->page->video()?->path();
        });
        $capture('close', fn() => $this->context->close());
        if (is_string($video) && is_file($video)) {
            $capture('video', static fn(): bool => copy($video, $artifacts . '/video.webm'));
        }
        self::remove($this->videos);
        if ([] !== $problems) {
            file_put_contents($artifacts . '/capture-problems.log', implode("\n", $problems) . "\n");
        }
    }

    /**
     * What the browser refused, or reported only, for the Content Security Policy of web: of every document that the page
     * showed, and of those that further tabs of the context, while open, remember in their console.
     *
     * @return list<string>
     */
    public function policyViolations(): array
    {
        $violations = [];
        foreach ($this->context->pages() as $page) {
            if ($page->isClosed()) {
                continue;
            }
            try {
                // Reading the history also delivers the events that are still on their way.
                $messages = $page->consoleMessages(['filter' => 'all']);
            } catch (PlaywrightException $exception) {
                // isClosed() knows only a tab closed through this very object.
                if ($page !== $this->page && str_contains($exception->getMessage(), 'has been closed')) {
                    continue;
                }

                throw $exception;
            }
            if ($page !== $this->page) {
                $violations = [...$violations, ...array_filter(array_map(self::violation(...), $messages), is_string(...))];
            }
        }

        return [...array_values($this->violations->getArrayCopy()), ...array_values($violations)];
    }

    /**
     * The text of a message about the policy of web, or null for any other, such as that of the provider's own policy.
     */
    private static function violation(ConsoleMessage $message): ?string
    {
        if (!str_contains($message->text(), 'Content Security Policy')) {
            return null;
        }
        $url = $message->location()['url'] ?? '';
        $url = is_string($url) ? $url : '';
        if (1 === preg_match('#^https?://#', $url) && !str_starts_with($url, Environment::app())) {
            return null;
        }

        return $message->text() . ' at ' . $url;
    }

    /**
     * The console messages and uncaught errors of the page, one per line.
     */
    private function console(): string
    {
        $lines = array_map(
            static function (ConsoleMessage $message): string {
                $location = $message->location();
                $url = $location['url'] ?? null;
                $line = $location['lineNumber'] ?? null;

                return sprintf(
                    '[%s] %s%s',
                    $message->type(),
                    $message->text(),
                    is_string($url) && '' !== $url ? sprintf(' (%s:%s)', $url, is_int($line) ? $line : '?') : '',
                );
            },
            $this->page->consoleMessages(),
        );
        foreach ($this->page->pageErrors() as $error) {
            $lines[] = sprintf('[pageerror] %s: %s', $error->name(), $error->stack() ?? $error->message());
        }

        return [] === $lines ? "(no console messages)\n" : implode("\n", $lines) . "\n";
    }

    private static function remove(string $directory): void
    {
        $files = glob($directory . '/*');
        foreach (false === $files ? [] : $files as $file) {
            unlink($file);
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
    }
}
