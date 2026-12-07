<?php

namespace Kukux\DigitalSignature\Client;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Kukux\DigitalSignature\Models\HubEvent;

/**
 * Client mode, phase 4 (docs/hub/sessions.md, "Webhooks from Kafka"): the
 * hub's signature topic, for an app that reads Kafka instead of getting
 * webhooks (signature:hub-app-delivery <app> kafka, and
 * SIGNATURE_HUB_CONSUME_SIGNATURES=true here).
 *
 * Each event does what its webhook would (HubWebhookHandler), once per event
 * id: the HubEvent row and the handler's changes commit together, so an
 * event that fails is retried by the consumer, and a redelivered one is
 * skipped.
 */
class HubSignatureEvents
{
    public const EVENTS = ['signature.updated', 'signature.revoked', 'signature.flagged', 'person.separated'];

    /** The envelope keys; the rest of a message is the webhook's data. */
    private const ENVELOPE = ['id', 'type', 'version', 'occurred_at', 'app'];

    public function __construct(private readonly HubWebhookHandler $handler) {}

    /**
     * @param  array<string, mixed>  $message
     * @return bool  Whether it was handled now (false: not one of ours, or seen before).
     */
    public function handle(array $message): bool
    {
        $type = (string) ($message['type'] ?? '');
        $id = $message['id'] ?? null;

        if (! in_array($type, self::EVENTS, true) || ! is_string($id) || $id === '') {
            return false;
        }

        $data = array_diff_key($message, array_flip(self::ENVELOPE));

        try {
            DB::transaction(function () use ($id, $type, $data) {
                HubEvent::create(['event_id' => substr($id, 0, 64), 'event' => $type, 'received_at' => now()]);
                $this->handler->handle($type, $data);
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }
}
