<?php

declare(strict_types=1);

namespace GardenManager\Platform\Temporal\Tests\Unit\Starter;

use Closure;
use GardenManager\Platform\Temporal\Starter\PendingStart;
use GardenManager\Platform\Temporal\Starter\ServiceUnavailable;
use GardenManager\Platform\Temporal\Starter\StartRefused;
use GardenManager\Platform\Temporal\Starter\TemporalWorkflowService;
use GardenManager\Platform\Temporal\Trace\StartTraceInterceptor;
use GardenManager\Platform\Temporal\Trace\TenantHeader;
use GardenManager\Platform\Temporal\Trace\TraceHeader;
use Google\Protobuf\Any;
use Google\Rpc\Status;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Temporal\Api\Common\V1\Payload;
use Temporal\Api\Enums\V1\WorkflowIdReusePolicy;
use Temporal\Api\Errordetails\V1\WorkflowExecutionAlreadyStartedFailure;
use Temporal\Api\Workflowservice\V1\StartWorkflowExecutionRequest;
use Temporal\Api\Workflowservice\V1\StartWorkflowExecutionResponse;
use Temporal\Client\GRPC\Context;
use Temporal\Client\GRPC\ContextInterface;
use Temporal\Client\GRPC\ServiceClientInterface;
use Temporal\Client\GRPC\StatusCode;
use Temporal\Exception\Client\CanceledException;
use Temporal\Exception\Client\ServiceClientException;
use Temporal\Exception\Client\TimeoutException;
use Temporal\Exception\TemporalException;

#[CoversClass(TemporalWorkflowService::class)]
#[CoversClass(StartTraceInterceptor::class)]
#[CoversClass(TraceHeader::class)]
final class TemporalWorkflowServiceTest extends TestCase
{
    private const string TRACEPARENT = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

    private int $connections = 0;
    private string $request = '';
    private ContextInterface $context;

    protected function setUp(): void
    {
        $this->context = Context::default();
    }

    /**
     * Frees the exceptions of the SDK: a process that ends with several of them alive may crash in ext-protobuf.
     */
    protected function tearDown(): void
    {
        gc_collect_cycles();
    }

    public function testItStartsTheWorkflowOfTheRowInTheTraceOfItsCommandAndTakesItsIdOnce(): void
    {
        $service = $this->service(static fn(): StartWorkflowExecutionResponse => new StartWorkflowExecutionResponse(['run_id' => 'run']));

        self::assertTrue($service->start(self::pending()));

        $request = new StartWorkflowExecutionRequest();
        $request->mergeFromString($this->request);
        self::assertSame('garden-manager', $request->getNamespace());
        self::assertSame('tenant-provisioning/01MAP3JAMFH5BFRS1CY3KEY89T', $request->getWorkflowId());
        self::assertSame('tenant-provisioning', $request->getWorkflowType()?->getName());
        self::assertSame('identity', $request->getTaskQueue()?->getName());
        self::assertSame(WorkflowIdReusePolicy::WORKFLOW_ID_REUSE_POLICY_REJECT_DUPLICATE, $request->getWorkflowIdReusePolicy());
        $input = [];
        foreach ($request->getInput()?->getPayloads() ?? [] as $payload) {
            $input[] = $payload->getData();
        }
        self::assertSame(['"01MAP3JAMFH5BFRS1CY3KEY89T"', '"0c275d7d-a690-5c05-880a-e5cb7243c36e"'], $input);
        $header = $request->getHeader()?->getFields()[TraceHeader::NAME] ?? null;
        self::assertInstanceOf(Payload::class, $header);
        self::assertSame(json_encode(['traceparent' => self::TRACEPARENT]), $header->getData());
        $tenant = $request->getHeader()?->getFields()[TenantHeader::NAME] ?? null;
        self::assertInstanceOf(Payload::class, $tenant);
        self::assertSame('"01MAP3JAMFH5BFRS1CY3KEY89T"', $tenant->getData());
    }

    public function testAnIdThatRunsOrHasRunCountsAsStarted(): void
    {
        $service = $this->service(static function (): never {
            $detail = new Any();
            $detail->pack(new WorkflowExecutionAlreadyStartedFailure(['run_id' => 'run']));

            throw self::failure(StatusCode::ALREADY_EXISTS, new Status(['code' => StatusCode::ALREADY_EXISTS, 'message' => 'Workflow execution already finished.', 'details' => [$detail]]));
        });

        self::assertFalse($service->start(self::pending()));
    }

    #[TestWith([StatusCode::UNAVAILABLE])]
    #[TestWith([StatusCode::RESOURCE_EXHAUSTED])]
    public function testAServiceThatDoesNotAnswerIsConnectedAgain(int $code): void
    {
        $service = $this->service(static fn(): never => throw self::failure($code));

        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            try {
                $service->start(self::pending());
                self::fail('The start succeeded.');
            } catch (ServiceUnavailable) {
                self::assertSame($attempt, $this->connections);
            }
        }
    }

    /**
     * @param class-string<TemporalException> $exception
     */
    #[TestWith([TimeoutException::class, StatusCode::DEADLINE_EXCEEDED])]
    #[TestWith([CanceledException::class, StatusCode::CANCELLED])]
    public function testATimeoutOrACancelledCallSaysNothingAboutTheWorkflow(string $exception, int $code): void
    {
        $this->expectException(ServiceUnavailable::class);

        $this->service(static fn(): never => throw new $exception('No answer.', $code))->start(self::pending());
    }

    public function testARefusalNamesTheStatusAndKeepsTheConnection(): void
    {
        $service = $this->service(static fn(): never => throw self::failure(StatusCode::INVALID_ARGUMENT));

        foreach ([1, 2] as $_) {
            try {
                $service->start(self::pending());
                self::fail('The start succeeded.');
            } catch (StartRefused $refused) {
                self::assertSame('INVALID_ARGUMENT', $refused->reason);
            }
        }
        self::assertSame(1, $this->connections);
    }

    private static function pending(): PendingStart
    {
        return new PendingStart(1, '01a2ac39-2ac8-6cba-dbc6-d4f582637031', '01MAP3JAMFH5BFRS1CY3KEY89T', 'tenant-provisioning', 'tenant-provisioning/01MAP3JAMFH5BFRS1CY3KEY89T', 'identity', ['01MAP3JAMFH5BFRS1CY3KEY89T', '0c275d7d-a690-5c05-880a-e5cb7243c36e'], self::TRACEPARENT);
    }

    private static function failure(int $code, ?Status $status = null): ServiceClientException
    {
        return new ServiceClientException((object) [
            'code' => $code,
            'details' => 'The answer of the server.',
            'metadata' => null === $status ? [] : ['grpc-status-details-bin' => [$status->serializeToString()]],
        ]);
    }

    /**
     * @param Closure(): StartWorkflowExecutionResponse $answer
     */
    private function service(Closure $answer): TemporalWorkflowService
    {
        return new TemporalWorkflowService('temporal:7233', 'garden-manager', 2000, new NullLogger(), connect: function () use ($answer): ServiceClientInterface {
            ++$this->connections;

            return $this->client($answer);
        });
    }

    /**
     * @param Closure(): StartWorkflowExecutionResponse $answer
     */
    private function client(Closure $answer): ServiceClientInterface&Stub
    {
        $client = self::createStub(ServiceClientInterface::class);
        $client->method('getContext')->willReturnCallback(fn(): ContextInterface => $this->context);
        $client->method('withContext')->willReturnCallback(function (ContextInterface $context) use ($client): ServiceClientInterface {
            $this->context = $context;

            return $client;
        });
        $client->method('StartWorkflowExecution')->willReturnCallback(function (StartWorkflowExecutionRequest $request) use ($answer): StartWorkflowExecutionResponse {
            $this->request = $request->serializeToString();

            return $answer();
        });

        return $client;
    }
}
