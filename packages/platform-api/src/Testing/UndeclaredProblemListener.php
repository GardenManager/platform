<?php

declare(strict_types=1);

namespace GardenManager\Platform\Api\Testing;

use GardenManager\Platform\Api\Http\Problem;
use GardenManager\Platform\Api\OpenApi\ApiOperations;
use GardenManager\Platform\Api\OpenApi\OperationProblems;
use LogicException;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * Fails a request of a test whose API Platform operation answers a problem that the operation does not declare. A 500
 * is the default response of every operation.
 *
 * It throws when the kernel terminates: the kernel ignores what a listener of kernel.response throws for a response to an
 * exception.
 */
final readonly class UndeclaredProblemListener
{
    /**
     * After the listeners that clean up.
     */
    public const int PRIORITY = -4096;

    public function __construct(
        private ApiOperations $operations,
        private OperationProblems $problems,
    ) {}

    public function __invoke(TerminateEvent $event): void
    {
        $response = $event->getResponse();
        $status = $response->getStatusCode();
        if ($status < 400 || 500 === $status) {
            return;
        }
        $operation = $this->operations->of($event->getRequest()->attributes->getString('_route'));
        if (null === $operation) {
            return;
        }
        $body = json_decode((string) $response->getContent(), true);
        $type = is_array($body) && is_string($body['type'] ?? null) ? $body['type'] : '';
        $declared = $this->problems->of($operation)[$type] ?? null;
        if (null === $declared || $declared->status !== $status || !is_array($body) || $declared->title !== ($body['title'] ?? null) || Problem::CONTENT_TYPE !== $response->headers->get('Content-Type')) {
            throw new LogicException(sprintf(
                'The operation "%s" answered the problem "%s" with the status %d and does not declare it; add it to its "%s".',
                $operation->route,
                $type,
                $status,
                ApiOperations::PROBLEMS,
            ));
        }
        foreach (array_keys($declared->extensions) as $member) {
            if (!isset($body[$member])) {
                throw new LogicException(sprintf('The operation "%s" answered the problem "%s" without the member %s that it declares.', $operation->route, $type, $member));
            }
        }
        foreach (array_keys($declared->headers) as $header) {
            if (!$response->headers->has($header)) {
                throw new LogicException(sprintf('The operation "%s" answered the problem "%s" without the header %s that it declares.', $operation->route, $type, $header));
            }
        }
    }
}
