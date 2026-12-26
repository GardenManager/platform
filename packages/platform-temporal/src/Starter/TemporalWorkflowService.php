<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Starter;

use Closure;
use GardenManager\Platform\Temporal\Trace\StartTraceInterceptor;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Contracts\Service\ResetInterface;
use Temporal\Client\ClientOptions;
use Temporal\Client\Common\RpcRetryOptions;
use Temporal\Client\GRPC\ServiceClient;
use Temporal\Client\GRPC\ServiceClientInterface;
use Temporal\Client\GRPC\StatusCode;
use Temporal\Client\WorkflowClient;
use Temporal\Client\WorkflowOptions;
use Temporal\Common\IdReusePolicy;
use Temporal\Exception\Client\CanceledException;
use Temporal\Exception\Client\ServiceClientException;
use Temporal\Exception\Client\TimeoutException;
use Temporal\Exception\Client\WorkflowExecutionAlreadyStartedException;
use Temporal\Interceptor\SimplePipelineProvider;

/**
 * Starts workflows through the client of the Temporal SDK, which needs ext-grpc. The reuse policy refuses an id that
 * runs or has run for as long as the namespace keeps the closed workflow. The caller does the retrying.
 */
final class TemporalWorkflowService implements WorkflowService, ResetInterface
{
    private const array UNAVAILABLE = [StatusCode::UNAVAILABLE, StatusCode::RESOURCE_EXHAUSTED];

    /** @var non-empty-string */
    private readonly string $address;
    /** @var non-empty-string */
    private readonly string $namespace;
    private ?ServiceClientInterface $service = null;

    /**
     * @param int                                     $timeout     milliseconds a start may take, connecting included
     * @param ClientCertificate|null                  $certificate null for a server without TLS
     * @param Closure(): ServiceClientInterface|null $connect
     */
    public function __construct(
        string $address,
        string $namespace,
        private readonly int $timeout,
        private readonly LoggerInterface $logger,
        private readonly ?ClientCertificate $certificate = null,
        private readonly ?Closure $connect = null,
    ) {
        if ('' === $address || '' === $namespace) {
            throw new InvalidArgumentException('The starter needs the address and the namespace of Temporal.');
        }
        $this->address = $address;
        $this->namespace = $namespace;
    }

    public function start(PendingStart $start): bool
    {
        if ('' === $start->workflowType) {
            throw new StartRefused(self::status(StatusCode::INVALID_ARGUMENT), new InvalidArgumentException('A workflow needs a type.'));
        }
        $this->service ??= match (true) {
            null !== $this->connect => ($this->connect)(),
            null !== $this->certificate => ServiceClient::createSSL($this->address, ...$this->certificate->read()),
            default => ServiceClient::create($this->address),
        };
        $client = WorkflowClient::create(
            $this->service,
            new ClientOptions()->withNamespace($this->namespace),
            interceptorProvider: new SimplePipelineProvider([new StartTraceInterceptor($start->traceparent, $start->tenantId)]),
            logger: $this->logger,
        )->withTimeout($this->timeout / 1000)->withRetryOptions(RpcRetryOptions::new()->withMaximumAttempts(1));
        $options = WorkflowOptions::new()
            ->withTaskQueue($start->taskQueue)
            ->withWorkflowId($start->workflowId)
            ->withWorkflowIdReusePolicy(IdReusePolicy::RejectDuplicate);

        try {
            $client->start($client->newUntypedWorkflowStub($start->workflowType, $options), ...$start->input);
        } catch (WorkflowExecutionAlreadyStartedException) {
            return false;
        } catch (TimeoutException|CanceledException $exception) {
            throw $this->unavailable($exception);
        } catch (ServiceClientException $exception) {
            if (in_array($exception->getCode(), self::UNAVAILABLE, true)) {
                throw $this->unavailable($exception);
            }

            throw new StartRefused(self::status($exception->getCode()), $exception);
        }

        return true;
    }

    public function reset(): void
    {
        $this->service?->close();
        $this->service = null;
    }

    /**
     * Closes the connection: gRPC waits up to two minutes before it connects a failed channel again.
     */
    private function unavailable(TimeoutException|CanceledException|ServiceClientException $exception): ServiceUnavailable
    {
        $this->reset();

        return new ServiceUnavailable($exception->getMessage(), previous: $exception);
    }

    private static function status(int $code): string
    {
        $name = array_search($code, new ReflectionClass(StatusCode::class)->getConstants(), true);

        return is_string($name) ? $name : 'STATUS_' . $code;
    }
}
