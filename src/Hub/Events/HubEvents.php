<?php

namespace Kukux\DigitalSignature\Hub\Events;

use Illuminate\Support\Str;
use Kukux\DigitalSignature\Hub\Webhooks\HubNotifier;
use Kukux\DigitalSignature\Models\HubOutboxMessage;
use Throwable;

/**
 * Session and device events for other apps (docs/hub/sessions.md, "Events").
 *
 *   SIGNATURE_HUB.LIVE.session  session.started · session.ended · session.revoked
 *   SIGNATURE_HUB.LIVE.device   device.paired · device.unpaired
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
 * as signed webhooks (signature.hub.events.webhooks).
 */
class HubEvents
{
    public const VERSION = 1;

    public function enabled(): bool
    {
        return config('signature.hub.events.driver', 'none') === 'kafka';
    }

    /**
     * @param  'session'|'device'  $kind
     * @param  array<string, mixed>  $data
     */
    public function record(string $kind, string $type, ?string $sub, int $userId, array $data): ?HubOutboxMessage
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

        if ($sub !== null && $kind === 'session' && in_array($type, ['session.ended', 'session.revoked'], true)) {
            $this->toWebhooks($sub, $type, $message);
        }

        if (! $this->enabled()) {
            return null;
        }

        return HubOutboxMessage::create([
            'event_id'    => $message['id'],
            'topic'       => (string) config("signature.hub.events.topics.{$kind}"),
            'message_key' => $sub ?? "user:{$userId}",
            'type'        => $type,
            'payload'     => $message,
        ]);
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
            app(HubNotifier::class)->sessionChanged($sub, $type, array_diff_key($message, ['type' => true, 'version' => true]));
        } catch (Throwable $e) {
            // A webhook is a convenience next to the outbox and the hub's
            // own check; it must never stop a sign-out.
            report($e);
        }
    }
}
