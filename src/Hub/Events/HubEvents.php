<?php

namespace Kukux\DigitalSignature\Hub\Events;

use Illuminate\Support\Str;
use Kukux\DigitalSignature\Hub\Webhooks\HubNotifier;
use Kukux\DigitalSignature\Models\HubOutboxMessage;
use Throwable;

/**
 * Session, device and signature events for other apps (docs/hub/sessions.md, "Events").
 *
 *   SIGNATURE_HUB.LIVE.session    session.started · session.ended · session.revoked
 *   SIGNATURE_HUB.LIVE.device     device.paired · device.unpaired
 *   SIGNATURE_HUB.LIVE.signature  signature.updated · signature.revoked ·
 *                                 signature.flagged · person.separated
 *                                 (HubNotifier; the same data as the webhooks)
 *
 * Each event is an outbox row written in the caller's transaction, so it
 * commits or rolls back with the change it describes; signature:hub-relay
 * publishes it afterwards. The message key is the person (`sub`), so one
 * person's events stay in order on one partition. An account that hasn't
 * said who it is yet has no sub, and is keyed `user:<id>`.
 *
 * Events carry identifiers and reasons only: never cookies, tokens, names
 * or addresses.
 *
 * Apps without broker access can also get session.ended / session.revoked
 * as signed webhooks (signature.hub.events.webhooks). With webhooks_from =
 * kafka, those webhooks come from signature:hub-webhook-feed instead, which
 * reads the same topics (phase 4): one source for every event.
 */
class HubEvents
{
    public const VERSION = 1;

    /** The envelope keys; the rest of a message is the event's data. */
    public const ENVELOPE = ['id', 'type', 'version', 'occurred_at', 'app'];

    public function enabled(): bool
    {
        return config('signature.hub.events.driver', 'none') === 'kafka';
    }

    /**
     * Webhooks to apps are written by signature:hub-webhook-feed from the
     * topics, not as events happen (phase 4). Only with Kafka on.
     */
    public function webhooksFromKafka(): bool
    {
        return $this->enabled() && config('signature.hub.events.webhooks_from', 'hub') === 'kafka';
    }

    /**
     * @param  'session'|'device'|'signature'  $kind
     * @param  array<string, mixed>  $data
     */
    public function record(string $kind, string $type, ?string $sub, ?int $userId, array $data): ?HubOutboxMessage
    {
        $message = [
            'id'          => (string) Str::ulid(),
            'type'        => $type,
            'version'     => self::VERSION,
            'occurred_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'sub'         => $sub,
            ...$data,
            'app'         => 'hub',
        ];

        if ($sub !== null && $kind === 'session' && in_array($type, ['session.ended', 'session.revoked'], true) && ! $this->webhooksFromKafka()) {
            $this->toWebhooks($sub, $type, $message);
        }

        if (! $this->enabled()) {
            return null;
        }

        return HubOutboxMessage::create([
            'event_id'    => $message['id'],
            // A host config published before topics existed: the defaults.
            'topic'       => (string) (config("signature.hub.events.topics.{$kind}") ?: 'SIGNATURE_HUB.LIVE.'.$kind),
            'message_key' => $sub ?? 'user:'.($userId ?? 0),
            'type'        => $type,
            'payload'     => $message,
        ]);
    }

    /**
     * The webhook `data` for a session event: the message without its type
     * and version (contracts.md §3). The same whichever path sends it.
     *
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    public static function sessionWebhookData(array $message): array
    {
        return array_diff_key($message, ['type' => true, 'version' => true]);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function toWebhooks(string $sub, string $type, array $message): void
    {
        if (! config('signature.hub.events.webhooks', true)) {
            return;
        }

        try {
            app(HubNotifier::class)->sessionChanged($sub, $type, self::sessionWebhookData($message));
        } catch (Throwable $e) {
            // A webhook is a convenience next to the outbox and the hub's
            // own check; it must never stop a sign-out.
            report($e);
        }
    }
}
