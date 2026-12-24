<?php

declare(strict_types=1);

namespace GardenManager\Platform\Audit\Tests\Integration\Read;

use GardenManager\Platform\Audit\Read\AuditedRead;
use GardenManager\Platform\Audit\Read\ReadMetrics;
use GardenManager\Platform\Audit\Read\ReadRecorder;
use GardenManager\Platform\Audit\Read\RecordSensitiveReadCommand;
use GardenManager\Platform\Audit\Read\RecordSensitiveReadCommandHandler;
use GardenManager\Platform\Audit\Read\SensitiveReadRoutes;
use GardenManager\Platform\Audit\Read\SensitiveReads;
use GardenManager\Platform\Audit\Tests\Fixture\AuditKernel;
use GardenManager\Platform\Audit\Tests\Fixture\Read\BedsController;
use GardenManager\Platform\Audit\Tests\Fixture\Tables;
use GardenManager\Platform\Cqrs\Authorization\CurrentPrincipal;
use GardenManager\Platform\Messaging\BestEffort\KafkaBestEffortPublisher;
use GardenManager\Platform\Messaging\Testing\EventContract;
use GardenManager\Platform\Messaging\Testing\RecordedBestEffort;
use GardenManager\Platform\Observability\Testing\CapturedLog;
use GardenManager\Platform\Observability\Testing\RecordedMetrics;
use GardenManager\Platform\Observability\Testing\RecordedSpans;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

/**
 * The reads of a kernel against platform_test: a sensitive one is an outbox row before the first byte of its answer, or
 * no answer, and a standard one goes to Kafka after it, or is counted as dropped.
 */
#[CoversClass(ReadRecorder::class)]
#[CoversClass(SensitiveReads::class)]
#[CoversClass(SensitiveReadRoutes::class)]
#[CoversClass(AuditedRead::class)]
#[CoversClass(ReadMetrics::class)]
#[CoversClass(RecordSensitiveReadCommand::class)]
#[CoversClass(RecordSensitiveReadCommandHandler::class)]
final class ReadRecorderTest extends KernelTestCase
{
    private const string TRACE = '4bf92f3577b34da6a3ce929d0e0e4736';
    private const string PARENT = '00-' . self::TRACE . '-00f067aa0ba902b7-01';

    /** What a loaded machine may add to the flush timeout. */
    private const int SLACK = 900;

    private Ulid $tenantId;
    private RecordedMetrics $metrics;
    private RecordedSpans $spans;

    protected function setUp(): void
    {
        Tables::create();
        CapturedLog::clear();
        RecordedBestEffort::clear();
        $this->tenantId = new Ulid();
        $this->metrics = RecordedMetrics::startInRequestWorker();
        $this->spans = RecordedSpans::start();
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        $this->spans->stop();
        $this->metrics->stop();
        parent::tearDown();
    }

    public function testAListOf500ResourcesIsOneEventWithTheirNumberAndTheFirst100Ids(): void
    {
        $response = $this->read('list?count=500');

        self::assertSame(200, $response->getStatusCode());
        $answer = json_decode((string) $response->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $answer);
        self::assertIsArray($answer->beds);
        self::assertCount(500, $answer->beds);
        self::assertContainsOnlyString($answer->beds);
        $event = $this->onlySensitiveEvent();
        self::assertSame(500, $event->data->count);
        self::assertSame(
            array_map(static fn(string $id): string => Ulid::fromString($id)->toRfc4122(), array_slice(array_values($answer->beds), 0, AuditedRead::MAX_IDS)),
            $event->data->ids,
        );
    }

    public function testTheEventNamesWhatWasReadByWhomInTheTraceOfTheRequest(): void
    {
        $this->read('list?count=2&shed=north&search=alice%40example.com&cursor=abc&limit=2');

        $event = $this->onlySensitiveEvent();
        self::assertSame((string) self::service(CurrentPrincipal::class)->get(), $event->actor);
        self::assertSame($this->tenantId->toBase32(), $event->tenant);
        self::assertStringStartsWith('00-' . self::TRACE . '-', $event->traceparent);
        self::assertSame(['sensitive', 'beds_list', 'garden.bed'], [$event->data->tier, $event->data->route, $event->data->resourceType]);
        self::assertObjectNotHasProperty('resourceId', $event->data);
        self::assertEquals((object) ['count' => '[masked]', 'shed' => 'north', 'search' => '[masked]'], $event->data->filter);
        self::assertStringNotContainsString('alice', json_encode($event, JSON_THROW_ON_ERROR));
    }

    public function testTheReadOfOneResourceNamesItAndCommitsNothingElse(): void
    {
        $bed = new Ulid();

        self::assertSame(200, $this->read('show/' . $bed)->getStatusCode());

        $event = $this->onlySensitiveEvent();
        self::assertSame($bed->toRfc4122(), $event->data->resourceId);
        self::assertSame([$bed->toRfc4122()], $event->data->ids);
        self::assertEquals(new stdClass(), $event->data->filter);
        $system = Tables::system();
        try {
            self::assertSame(0, $system->fetchOne('SELECT count(*) FROM audit_garden'));
        } finally {
            $system->close();
        }
    }

    public function testASensitiveReadOutsideEveryTenantIsAnEventOfTheCell(): void
    {
        self::assertSame(200, $this->request('/v1/nurseries?search=alice%40example.com')->getStatusCode());

        self::assertSame([], Tables::outboxEvents(AuditedRead::TYPE));
        $events = Tables::outboxEvents(AuditedRead::CELL_TYPE);
        self::assertCount(1, $events);
        ['tenant_id' => $tenant, 'event' => $event] = $events[0];
        self::assertNull($tenant);
        self::assertObjectNotHasProperty('tenant', $event);
        self::assertSame((string) self::service(CurrentPrincipal::class)->get(), $event->actor);
        self::assertInstanceOf(stdClass::class, $event->data);
        self::assertSame(['sensitive', 'nurseries', 'garden.nursery', 1], [$event->data->tier, $event->data->route, $event->data->resourceType, $event->data->count]);
        self::assertEquals((object) ['search' => '[masked]'], $event->data->filter);
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditedRead::CELL_TYPE)->assertProduced($event);
    }

    public function testASensitiveReadOfTheCellWhoseRecordCannotBeWrittenAnswersAnErrorAndNoData(): void
    {
        Tables::refuseOutboxRows();

        $response = $this->request('/v1/nurseries');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString(BedsController::DATA, (string) $response->getContent());
    }

    #[TestWith(['list'])]
    #[TestWith(['stream'])]
    public function testASensitiveReadWhoseRecordCannotBeWrittenAnswersAnErrorAndNoData(string $path): void
    {
        Tables::refuseOutboxRows();

        $response = $this->read($path);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
        self::assertStringNotContainsString(BedsController::DATA, self::sent($response));
        self::assertSame([], Tables::outboxEvents(AuditedRead::TYPE));
    }

    public function testAStreamedSensitiveReadIsRecordedBeforeItsFirstByte(): void
    {
        $response = $this->read('stream');

        self::assertCount(1, Tables::outboxEvents(AuditedRead::TYPE), 'The record is committed before the answer is sent.');
        self::assertSame(BedsController::DATA, self::sent($response));
    }

    #[TestWith(['silent'])]
    #[TestWith(['silentStandard'])]
    public function testAReadThatReportsNothingAnswersNoData(string $path): void
    {
        $response = $this->read($path);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString(BedsController::DATA, self::sent($response));
    }

    public function testAStandardReadOutsideEveryTenantAnswersNoData(): void
    {
        $response = $this->request('/v1/beds');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString(BedsController::DATA, self::sent($response));
    }

    public function testAnAnswerWithoutDataIsNoRead(): void
    {
        self::assertSame(404, $this->read('failing')->getStatusCode());

        self::assertSame([], Tables::outboxEvents(AuditedRead::TYPE));
    }

    public function testAStandardReadGoesToKafkaAfterTheAnswerAndWritesNothing(): void
    {
        self::getContainer()->set(KafkaBestEffortPublisher::class, new RecordedBestEffort());
        $kernel = self::$kernel;
        self::assertInstanceOf(AuditKernel::class, $kernel);
        $request = self::requestOf('/v1/tenants/' . $this->tenantId . '/beds/standard?shed=north');

        $response = $kernel->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"readOnly":"on"', (string) $response->getContent());
        self::assertSame([], RecordedBestEffort::events(), 'Nothing is sent before the answer.');

        $kernel->terminate($request, $response);

        self::assertSame([], Tables::outboxEvents(AuditedRead::TYPE));
        $events = RecordedBestEffort::events();
        self::assertCount(1, $events);
        $event = $events[0];
        self::assertContract($event);
        self::assertInstanceOf(stdClass::class, $event->data);
        self::assertSame('standard', $event->data->tier);
        self::assertEquals((object) ['shed' => '[masked]'], $event->data->filter);
        self::assertSame([['value' => 1, 'attributes' => ['outcome' => 'delivered']]], $this->standardReads());
    }

    public function testWithKafkaUnavailableAStandardReadAnswersWithinTheFlushTimeoutAndIsCountedAsDropped(): void
    {
        $started = hrtime(true);

        $response = $this->read('standard');

        self::assertLessThan(KafkaBestEffortPublisher::DEFAULT_FLUSH_TIMEOUT + self::SLACK, (hrtime(true) - $started) / 1_000_000);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(BedsController::DATA, (string) $response->getContent());
        self::assertSame([['value' => 1, 'attributes' => ['outcome' => 'dropped']]], $this->standardReads());

        $this->read('standard');

        self::assertSame([['value' => 1, 'attributes' => ['outcome' => 'dropped']]], $this->standardReads(), 'Each request adds its own.');
    }

    private function read(string $path): Response
    {
        return $this->request('/v1/tenants/' . $this->tenantId . '/beds/' . $path);
    }

    /**
     * Handles the request as a worker does; the answer is not sent.
     */
    private function request(string $uri): Response
    {
        $kernel = self::$kernel;
        self::assertInstanceOf(AuditKernel::class, $kernel);
        $request = self::requestOf($uri);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private static function requestOf(string $uri): Request
    {
        return Request::create($uri, server: ['HTTP_TRACEPARENT' => self::PARENT]);
    }

    private static function sent(Response $response): string
    {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    /**
     * @return list<array{value: float|int, attributes: array<array-key, mixed>}>
     */
    private function standardReads(): array
    {
        return $this->metrics->points(ReadMetrics::STANDARD_READS);
    }

    /**
     * @return stdClass&object{actor: string, tenant: string, traceparent: string, data: stdClass}
     */
    private function onlySensitiveEvent(): stdClass
    {
        $events = Tables::outboxEvents(AuditedRead::TYPE);
        self::assertCount(1, $events);
        self::assertSame($this->tenantId->toRfc4122(), $events[0]['tenant_id']);
        self::assertContract($events[0]['event']);

        /** @var stdClass&object{actor: string, tenant: string, traceparent: string, data: stdClass} */
        return $events[0]['event'];
    }

    private static function assertContract(stdClass $event): void
    {
        new EventContract(dirname(__DIR__, 5) . '/contracts/events', AuditedRead::TYPE)->assertProduced($event);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    protected static function getKernelClass(): string
    {
        return AuditKernel::class;
    }
}
