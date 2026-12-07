<?php

namespace Kukux\DigitalSignature\Contracts;

/**
 * Sends one hub event to the message bus (docs/hub/sessions.md, "Kafka").
 * The relay (signature:hub-relay) calls it for each outbox row, in order,
 * and marks the row published only when it returns. Throw to retry later.
 */
interface HubEventPublisher
{
    /**
     * @param  array<string, mixed>  $message  The event envelope: id, type, version, occurred_at, sub, …
     */
    public function publish(string $topic, string $key, array $message): void;
}
