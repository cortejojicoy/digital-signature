<?php

namespace Kukux\DigitalSignature\Hub\Events;

use Kukux\DigitalSignature\Contracts\HubEventPublisher;
use RuntimeException;

/** SIGNATURE_HUB_EVENTS_DRIVER=none: nothing is written to the outbox, so nothing is ever relayed. */
class NullHubEventPublisher implements HubEventPublisher
{
    public function publish(string $topic, string $key, array $message): void
    {
        throw new RuntimeException('Hub events are off (SIGNATURE_HUB_EVENTS_DRIVER=none). Set it to kafka to relay them.');
    }
}
