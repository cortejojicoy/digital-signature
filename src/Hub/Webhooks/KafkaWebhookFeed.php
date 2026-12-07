<?php

namespace Kukux\DigitalSignature\Hub\Webhooks;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kukux\DigitalSignature\Hub\Events\HubEvents;
use Kukux\DigitalSignature\Models\HubEvent;

/**
 * Phase 4 (docs/hub/sessions.md, "Webhooks from Kafka"): the hub's own
 * consumer of its topics turns each broadcast event into webhooks for the
 * apps that can't reach the broker. Run by signature:hub-webhook-feed when
 * SIGNATURE_HUB_WEBHOOKS_FROM=kafka.
 *
 * Kafka delivers at least once, so each event id is fanned out once: the
 * HubEvent row and the webhook rows commit together, and a redelivered id
 * finds its row and does nothing.
 *
 * The webhook `data` is what the hub sent before Kafka: signature events
 * without the envelope, session events without type and version
 * (contracts.md §3).
 */
class KafkaWebhookFeed
{
    public function __construct(private readonly HubNotifier $notifier) {}

    /**
     * @param  array<string, mixed>  $message
     * @return int  Webhooks written (0 for an event already handled, or one apps don't get).
     */
    public function handle(array $message): int
    {
        $type = (string) ($message['type'] ?? '');
        $id = $message['id'] ?? null;
        $sub = $message['sub'] ?? null;

        if (! in_array($type, HubNotifier::BROADCAST, true) || ! is_string($id) || $id === '' || ! is_string($sub) || $sub === '') {
            return 0;
        }

        $data = str_starts_with($type, 'session.')
            ? HubEvents::sessionWebhookData($message)
            : array_diff_key($message, array_flip(HubEvents::ENVELOPE));

        try {
            return DB::transaction(function () use ($id, $type, $sub, $data) {
                HubEvent::create(['event_id' => 'feed:'.substr($id, 0, 59), 'event' => $type, 'received_at' => now()]);

                return $this->notifier->fanOut($sub, $type, $data);
            });
        } catch (UniqueConstraintViolationException) {
            return 0;
        }
    }
}
