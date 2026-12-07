<?php

namespace Kukux\DigitalSignature\Console\Hub\Webhooks;

use Illuminate\Console\Command;
use JsonException;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Facades\Kafka;
use Kukux\DigitalSignature\Hub\Webhooks\KafkaWebhookFeed;
use Throwable;

/**
 * Hub mode, phase 4 (docs/hub/sessions.md, "Webhooks from Kafka"): reads the
 * session and signature topics and writes the webhooks for apps that can't
 * reach the broker, so the hub's events have one source. Long-lived, next to
 * signature:hub-relay, with SIGNATURE_HUB_WEBHOOKS_FROM=kafka.
 *
 *   php artisan signature:hub-webhook-feed
 *
 * The webhooks themselves are still delivered (and retried) by the queue and
 * signature:hub-webhooks, as before.
 */
class HubWebhookFeedCommand extends Command
{
    protected $signature = 'signature:hub-webhook-feed
        {--max=0 : Stop after this many messages (0 runs until stopped)}
        {--stop-at-end : Stop once every assigned partition is caught up}';

    protected $description = 'Write webhooks for apps without broker access from the hub\'s Kafka topics';

    private int $written = 0;

    public function handle(KafkaWebhookFeed $feed): int
    {
        if (! class_exists(Kafka::class)) {
            $this->components->error('signature:hub-webhook-feed needs mateusjunges/laravel-kafka: composer require mateusjunges/laravel-kafka');

            return self::FAILURE;
        }

        if (config('signature.hub.events.driver', 'none') !== 'kafka' || config('signature.hub.events.webhooks_from', 'hub') !== 'kafka') {
            $this->components->error('Set SIGNATURE_HUB_EVENTS_DRIVER=kafka and SIGNATURE_HUB_WEBHOOKS_FROM=kafka first: otherwise the hub already writes these webhooks itself.');

            return self::FAILURE;
        }

        $topics = array_values(array_filter([
            (string) (config('signature.hub.events.topics.session') ?: 'SIGNATURE_HUB.LIVE.session'),
            (string) (config('signature.hub.events.topics.signature') ?: 'SIGNATURE_HUB.LIVE.signature'),
        ]));
        $group = (string) config('signature.hub.events.feed_group', 'signature-hub-webhooks');

        $this->components->twoColumnDetail('Brokers', (string) config('kafka.brokers'));
        $this->components->twoColumnDetail('Topics', implode(', ', $topics));
        $this->components->twoColumnDetail('Group', $group);

        $builder = Kafka::consumer($topics, $group)
            ->withSecurityProtocol((string) config('kafka.securityProtocol', 'PLAINTEXT'))
            ->withAutoCommit()
            ->retryFailedMessages(3, 1000)
            ->stopOnFailure(fn (Throwable $e): bool => ! $e instanceof JsonException)
            ->withHandler(fn (ConsumerMessage $message) => $this->consume($feed, $message));

        // The consumer builder doesn't read kafka.sasl on its own.
        if (filled(config('kafka.sasl.username'))) {
            $builder->withSasl(
                (string) config('kafka.sasl.username'),
                (string) config('kafka.sasl.password'),
                (string) config('kafka.sasl.mechanisms'),
                (string) config('kafka.securityProtocol'),
            );
        }

        if (($max = (int) $this->option('max')) > 0) {
            $builder->withMaxMessages($max);
        }

        if ($this->option('stop-at-end')) {
            $builder->stopAfterLastMessage();
        }

        try {
            $builder->build()->consume();
        } catch (Throwable $e) {
            report($e);
            $this->components->error("Consumer stopped: {$e->getMessage()}");

            return self::FAILURE;
        } finally {
            $this->components->info("Wrote {$this->written} webhook(s).");
        }

        return self::SUCCESS;
    }

    private function consume(KafkaWebhookFeed $feed, ConsumerMessage $message): void
    {
        $body = $message->getBody();

        try {
            $event = is_array($body) ? $body : json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            logger()->warning('Skipped a hub event that is not JSON.', ['offset' => $message->getOffset()]);

            return;
        }

        if (is_array($event)) {
            $this->written += $feed->handle($event);
        }
    }
}
