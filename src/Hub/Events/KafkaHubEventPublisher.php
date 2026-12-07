<?php

namespace Kukux\DigitalSignature\Hub\Events;

use Junges\Kafka\Facades\Kafka;
use Kukux\DigitalSignature\Contracts\HubEventPublisher;
use RuntimeException;

/**
 * Publishes through mateusjunges/laravel-kafka, with the host's
 * config/kafka.php (brokers, security protocol, SASL). acks=all and an
 * idempotent producer: a retry after a lost acknowledgement never writes
 * the event twice, and an acknowledged event is on every in-sync replica.
 */
class KafkaHubEventPublisher implements HubEventPublisher
{
    public function publish(string $topic, string $key, array $message): void
    {
        if (! class_exists(Kafka::class)) {
            throw new RuntimeException('SIGNATURE_HUB_EVENTS_DRIVER=kafka needs mateusjunges/laravel-kafka: composer require mateusjunges/laravel-kafka');
        }

        $producer = Kafka::publish()
            ->onTopic($topic)
            ->withKafkaKey($key)
            ->withHeaders(['event-type' => (string) ($message['type'] ?? ''), 'event-id' => (string) ($message['id'] ?? '')])
            ->withBody($message)
            ->withConfigOptions([
                'acks'               => 'all',
                'enable.idempotence' => 'true',
            ]);

        // The producer builder doesn't read kafka.sasl on its own.
        if (filled(config('kafka.sasl.username'))) {
            $producer->withSasl(
                (string) config('kafka.sasl.username'),
                (string) config('kafka.sasl.password'),
                (string) config('kafka.sasl.mechanisms'),
                (string) config('kafka.securityProtocol'),
            );
        }

        if (! $producer->send()) {
            throw new RuntimeException("Kafka did not accept the {$topic} event.");
        }
    }
}
