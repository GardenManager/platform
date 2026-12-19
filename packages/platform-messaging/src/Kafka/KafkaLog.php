<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Kafka;

use OpenTelemetry\API\Trace\Span;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RdKafka\Conf;

/**
 * The log lines and the errors of a librdkafka client as records of the kafka channel: the text of a line is the
 * message, its facility, the client and the thread of librdkafka are in the context. librdkafka queues both, and the
 * poll(), consume() and flush() of the client serve them in the PHP thread; what is still queued when the client is
 * destroyed is dropped. A record belongs to no trace, also when a span of the record in process is active.
 */
final readonly class KafkaLog
{
    public const string CHANNEL = 'kafka';

    /**
     * Lines of normal operation that librdkafka logs as warnings, by facility and a part of the text, with their level.
     */
    public const array EXPECTED = [
        ['facility' => 'CONFWARN', 'text' => 'enable.gapless.guarantee is experimental', 'level' => LogLevel::INFO],
        ['facility' => 'GETPID', 'text' => 'Coordinator load in progress: retrying', 'level' => LogLevel::INFO],
    ];

    /**
     * The syslog levels of librdkafka.
     */
    private const array LEVELS = [
        LogLevel::EMERGENCY,
        LogLevel::ALERT,
        LogLevel::CRITICAL,
        LogLevel::ERROR,
        LogLevel::WARNING,
        LogLevel::NOTICE,
        LogLevel::INFO,
        LogLevel::DEBUG,
    ];

    private const string THREAD = '/^\[thrd:([^\]]*)\]: /';

    public function __construct(private LoggerInterface $logger) {}

    /**
     * Sends the log lines and the errors of the client that $conf configures to the logger, named $client. setLogCb()
     * also sets log.queue, which must stay true: without it librdkafka would call PHP from a thread of its own.
     */
    public function attach(Conf $conf, string $client): void
    {
        $conf->setLogCb(function (mixed $kafka, int $level, string $facility, string $message) use ($client): void {
            $this->line($client, $level, $facility, $message);
        });
        $conf->setErrorCb(function (mixed $kafka, int $error, string $reason) use ($client): void {
            $this->error($client, $error, $reason);
        });
    }

    public function line(string $client, int $level, string $facility, string $message): void
    {
        $context = ['facility' => $facility, 'client' => $client];
        if (1 === preg_match(self::THREAD, $message, $thread)) {
            $context['thread'] = $thread[1];
            $message = substr($message, strlen($thread[0]));
        }
        $this->log(self::level($level, $facility, $message), $message, $context);
    }

    /**
     * An error of the client is a warning only when no log line says it: librdkafka logs every other one with its
     * facility, such as FAIL for a broker it cannot reach and FATAL for a fatal error.
     */
    public function error(string $client, int $error, string $reason): void
    {
        $this->log(
            RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN === $error ? LogLevel::WARNING : LogLevel::DEBUG,
            'The Kafka client {client} reported {error}: {reason}',
            ['client' => $client, 'error' => rd_kafka_err2str($error), 'reason' => $reason, 'code' => $error],
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    private function log(string $level, string $message, array $context): void
    {
        $scope = Span::getInvalid()->activate();
        try {
            $this->logger->log($level, $message, $context);
        } finally {
            $scope->detach();
        }
    }

    private static function level(int $level, string $facility, string $message): string
    {
        foreach (self::EXPECTED as $expected) {
            if ($expected['facility'] === $facility && str_contains($message, $expected['text'])) {
                return $expected['level'];
            }
        }

        return self::LEVELS[clamp($level, 0, 7)];
    }
}
