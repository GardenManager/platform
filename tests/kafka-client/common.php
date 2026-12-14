<?php

declare(strict_types=1);

use Koco\Kafka\Messenger\KafkaReceiver;
use Koco\Kafka\Messenger\KafkaReceiverProperties;
use Koco\Kafka\Messenger\KafkaSender;
use Koco\Kafka\Messenger\KafkaSenderProperties;
use Koco\Kafka\RdKafka\RdKafkaFactory;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use Psr\Log\NullLogger;
use RdKafka\Conf;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

require __DIR__ . '/vendor/autoload.php';

const KEY = 'aggregate-1';
const TRACE = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';

function check(bool $passed, string $reason): void
{
    if (!$passed) {
        throw new RuntimeException($reason);
    }
}

function configuration(): Conf
{
    $conf = new Conf();
    $conf->set('bootstrap.servers', 'kafka:9092');

    return $conf;
}

final readonly class Record
{
    public function __construct(public string $id) {}

    public function headers(): array
    {
        $propagator = TraceContextPropagator::getInstance();
        $headers = [];
        $propagator->inject($headers, context: $propagator->extract(['traceparent' => TRACE]));

        return $headers;
    }

    public static function read(string $id, string $key, array $headers): self
    {
        check($key === KEY, 'Unexpected aggregate key');
        $context = TraceContextPropagator::getInstance()->extract($headers);
        $parent = Span::fromContext($context)->getContext();
        check($parent->isRemote() && $headers['traceparent'] === TRACE, 'Lost trace context');

        return new self($id);
    }
}

final class RecordSerializer implements SerializerInterface
{
    public function encode(Envelope $envelope): array
    {
        $record = $envelope->getMessage();

        return ['body' => $record->id, 'key' => KEY, 'headers' => $record->headers()];
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        return new Envelope(Record::read($encodedEnvelope['body'], $encodedEnvelope['key'], $encodedEnvelope['headers']));
    }
}

function sender(Conf $conf, string $topic): KafkaSender
{
    return new KafkaSender(new NullLogger(), new RecordSerializer(), new RdKafkaFactory(), new KafkaSenderProperties($conf, $topic, 15000, 0));
}

function receiver(Conf $conf, string $topic): KafkaReceiver
{
    return new KafkaReceiver(new NullLogger(), new RecordSerializer(), new RdKafkaFactory(), new KafkaReceiverProperties($conf, $topic, 250, false));
}

function stopOnTerm(): Closure
{
    $stopping = false;
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use (&$stopping): void {
        $stopping = true;
    });

    return static function () use (&$stopping): bool {
        return $stopping;
    };
}
