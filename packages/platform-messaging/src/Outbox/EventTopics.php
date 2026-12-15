<?php

declare(strict_types=1);

namespace GardenManager\Platform\Messaging\Outbox;

use InvalidArgumentException;
use JsonException;
use LogicException;

/**
 * The Kafka topic of each event type, from the channels of the AsyncAPI catalog: the address of the channel that
 * lists the type as the name of a message. A dead-letter channel carries no event type.
 */
final readonly class EventTopics
{
    /**
     * The suffix of the topic that holds the dead letters of a topic.
     */
    public const string DEAD_LETTERS = '.dlq';

    /**
     * @param array<string, string> $topics by event type
     */
    public function __construct(private array $topics) {}

    /**
     * @throws InvalidArgumentException when no channel carries the type
     */
    public function of(string $type): string
    {
        return $this->topics[$type] ?? throw new InvalidArgumentException(sprintf('No channel of the event catalog carries the event type "%s".', $type));
    }

    /**
     * Reads the topics from asyncapi.json in $directory.
     *
     * @return array<string, string> by event type
     *
     * @throws LogicException when the catalog cannot be read or names a type on two topics
     */
    public static function read(string $directory): array
    {
        $file = $directory . '/asyncapi.json';
        $json = is_file($file) ? file_get_contents($file) : false;
        if (false === $json) {
            throw new LogicException(sprintf('The event catalog %s cannot be read.', $file));
        }
        try {
            $catalog = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new LogicException(sprintf('The event catalog %s is not valid JSON.', $file), previous: $exception);
        }
        $channels = is_array($catalog) ? $catalog['channels'] ?? [] : null;
        if (!is_array($channels)) {
            throw new LogicException(sprintf('The event catalog %s has no channels.', $file));
        }

        $topics = [];
        foreach ($channels as $key => $channel) {
            $address = is_array($channel) ? $channel['address'] ?? null : null;
            $messages = is_array($channel) ? $channel['messages'] ?? [] : null;
            if (!is_string($address) || '' === $address || !is_array($messages)) {
                throw new LogicException(sprintf('The channel "%s" of the event catalog needs an address and a map of messages.', $key));
            }
            if (str_ends_with($address, self::DEAD_LETTERS)) {
                continue;
            }
            foreach ($messages as $message) {
                $type = self::message($catalog, $message)['name'] ?? null;
                if (!is_string($type) || '' === $type) {
                    throw new LogicException(sprintf('A message of the channel "%s" of the event catalog has no name.', $key));
                }
                if (isset($topics[$type]) && $topics[$type] !== $address) {
                    throw new LogicException(sprintf('The event type "%s" is on the topics %s and %s.', $type, $topics[$type], $address));
                }
                $topics[$type] = $address;
            }
        }
        ksort($topics);

        return $topics;
    }

    /**
     * A message of a channel, following a reference to the components of the catalog.
     *
     * @param array<mixed> $catalog
     *
     * @return array<mixed>
     */
    private static function message(array $catalog, mixed $message): array
    {
        $reference = is_array($message) ? $message['$ref'] ?? null : null;
        if (is_string($reference)) {
            $name = preg_match('~^#/components/messages/([^/]+)$~D', $reference, $match) === 1 ? $match[1] : null;
            $components = $catalog['components'] ?? null;
            $messages = is_array($components) ? $components['messages'] ?? null : null;
            $message = null !== $name && is_array($messages) ? $messages[$name] ?? null : null;
            if (!is_array($message)) {
                throw new LogicException(sprintf('The message reference "%s" of the event catalog leads nowhere.', $reference));
            }
        }

        return is_array($message) ? $message : [];
    }
}
