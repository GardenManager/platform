<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use GardenManager\Platform\ApiClient\Exception\ApiProblemException;
use GardenManager\Web\Error\Application\Query\ApiFailures;
use GardenManager\Web\Error\Application\View\Presentation;
use GardenManager\Web\Shell\Application\Query\TurboRequest;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Throwable;
use Twig\Error\Error as TwigError;

/**
 * Turns a failed call of a service API that no code handled, also one that Twig wrapped, into a PresentedApiFailure,
 * as ApiFailures presents it, which Symfony then logs and ErrorPageRenderer answers. An error page keeps its status. A
 * toast shows on a page that stays, with the status of the API; on a request whose page does not stay, there is no
 * page for it, and it is the error page of 500, as are form errors; but a 429 is a page of 429 with its text and its
 * Retry-After.
 */
#[AsEventListener(priority: self::PRIORITY)]
final readonly class PresentApiFailures
{
    /** After the login restarts on a refused token, before Symfony logs the exception. */
    public const int PRIORITY = 8;

    public function __construct(
        private ApiFailures $failures,
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $thrown = $event->getThrowable();
        $failure = self::failure($thrown);
        if (null === $failure) {
            return;
        }
        $presented = $this->failures->of($failure);
        $page = Presentation::ErrorPage === $presented->presentation;
        $toast = !$page && TurboRequest::keepsPage($event->getRequest());
        $limited = $failure instanceof ApiProblemException && 429 === $failure->status();

        $event->setThrowable(new PresentedApiFailure(
            match (true) {
                $page => $presented->status,
                ($toast || $limited) && $failure instanceof ApiProblemException => $failure->status(),
                default => 500,
            },
            $page || $toast || $limited ? $presented->message : null,
            $toast,
            $failure,
            $thrown,
            $limited ? $failure->problem->retryAfter : null,
        ));
    }

    private static function failure(Throwable $thrown): ?ApiException
    {
        $current = $thrown;
        while ($current instanceof TwigError && null !== $current->getPrevious()) {
            $current = $current->getPrevious();
        }

        return $current instanceof ApiException ? $current : null;
    }
}
