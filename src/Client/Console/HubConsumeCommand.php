<?php

namespace Kukux\DigitalSignature\Client\Console;

use Illuminate\Console\Command;
use JsonException;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Facades\Kafka;
use Kukux\DigitalSignature\Client\HubClientSessions;
use Kukux\DigitalSignature\Client\HubSignatureEvents;
use Throwable;

/**
 * Client mode: reads the hub's session topic and signs people out here when
 * their hub session ended (docs/hub/sessions.md, "In each app"). Run it as a
 * long-lived process, like the HR consumer, with this app's own group id:
 *
 *   SIGNATURE_HUB_CONSUMER_GROUP_ID=performance-signature-sessions
 *   php artisan signature:hub-consume
 *
 * At least once: an offset is committed only after its message is handled,
 * and a redelivered event id is skipped (HubClientSessions::handle). A body
 * that isn't JSON is logged and skipped, since retrying can't fix it.
 *
 * With SIGNATURE_HUB_CONSUME_SIGNATURES=true it also reads the signature
 * topic (signature.*, person.separated) and does what those webhooks would
 * (HubSignatureEvents). Turn it on together with
 * `signature:hub-app-delivery <this app> kafka` at the hub, which stops the
 * webhooks for them.
 */
class HubConsumeCommand extends Command
{
    protected $signature = 'signature:hub-consume
        {--max=0 : Stop after this many messages (0 runs until stopped)}
        {--stop-at-end : Stop once every assigned partition is caught up}';

    protected $description = 'Sign people out here when their UPLB Signature session ends (Kafka)';

    private int $ended = 0;

    private int $signatureEvents = 0;

    public function handle(HubClientSessions $sessions, HubSignatureEvents $signatures): int
    {
        if (! class_exists(Kafka::class)) {
            $this->components->error('signature:hub-consume needs mateusjunges/laravel-kafka: composer require mateusjunges/laravel-kafka');

            return self::FAILURE;
        }

        $topic = (string) config('signature.hub.consumer.topic');
        $group = (string) config('signature.hub.consumer.group_id');

        if ($topic === '' || $group === '') {
            $this->components->error('Set SIGNATURE_HUB_CONSUMER_GROUP_ID to this app\'s own consumer group (for example performance-signature-sessions).');

            return self::FAILURE;
        }

        $topics = [$topic];

        if (config('signature.hub.consumer.signatures', false)) {
            $topics[] = (string) (config('signature.hub.consumer.signature_topic') ?: 'SIGNATURE_HUB.LIVE.signature');
        }

        $this->components->twoColumnDetail('Brokers', (string) config('kafka.brokers'));
        $this->components->twoColumnDetail('Topics', implode(', ', $topics));
        $this->components->twoColumnDetail('Group', $group);

        $builder = Kafka::consumer($topics, $group)
            ->withSecurityProtocol((string) config('kafka.securityProtocol', 'PLAINTEXT'))
            ->withAutoCommit()
            ->retryFailedMessages(3, 1000)
            ->stopOnFailure(fn (Throwable $e): bool => ! $e instanceof JsonException)
            ->withHandler(fn (ConsumerMessage $message) => $this->consume($sessions, $signatures, $message));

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
            $this->components->info("Ended {$this->ended} session(s) here.");

            if ($this->signatureEvents > 0) {
                $this->components->info("Handled {$this->signatureEvents} signature event(s).");
            }
        }

        return self::SUCCESS;
    }

    private function consume(HubClientSessions $sessions, HubSignatureEvents $signatures, ConsumerMessage $message): void
    {
        $body = $message->getBody();

        try {
            $event = is_array($body) ? $body : json_decode((string) $body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            logger()->warning('Skipped a hub session event that is not JSON.', ['offset' => $message->getOffset()]);

            return;
        }

        if (! is_array($event)) {
            return;
        }

        if (in_array($event['type'] ?? null, HubSignatureEvents::EVENTS, true)) {
            if ($signatures->handle($event)) {
                $this->signatureEvents++;
                $this->line(sprintf('  %s %s', $event['type'], $event['sub'] ?? ''));
            }

            return;
        }

        if ($sessions->handle($event)) {
            $this->ended++;
            $this->line(sprintf('  %s %s (%s)', $event['type'] ?? '', $event['sid'] ?? '', $event['reason'] ?? ''));
        }
    }
}
