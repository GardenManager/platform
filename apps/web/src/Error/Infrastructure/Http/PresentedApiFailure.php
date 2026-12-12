<?php

declare(strict_types=1);

namespace GardenManager\Web\Error\Infrastructure\Http;

use GardenManager\Platform\ApiClient\Exception\ApiException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Translation\TranslatableInterface;
use Throwable;

/**
 * A failed call of a service API as web answers it: an error page, or a toast on the page that sent the request, with
 * its status and text. The previous exception is the failure as it was thrown, also when Twig wrapped it.
 */
final class PresentedApiFailure extends HttpException
{
    /**
     * @param TranslatableInterface|null $text the text of the page or the toast, null for the generic one of the status
     */
    public function __construct(
        int $status,
        public readonly ?TranslatableInterface $text,
        public readonly bool $toast,
        ApiException $failure,
        Throwable $thrown,
    ) {
        parent::__construct($status, $failure->getMessage(), $thrown);
    }
}
