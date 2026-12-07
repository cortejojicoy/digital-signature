<?php

namespace Kukux\DigitalSignature\Hub\Sessions\Listeners;

use Kukux\DigitalSignature\Events\DeviceRevoked;
use Kukux\DigitalSignature\Hub\Events\HubEvents;
use Kukux\DigitalSignature\Hub\Sessions\HubSessions;
use Kukux\DigitalSignature\Models\HubSession;
use Kukux\DigitalSignature\Models\Identity;

/**
 * A computer stopped being paired: unpaired in the agent or on the web,
 * released by an admin, retired by a transfer or separation. Every browser
 * it signed in is signed out (session.revoked, reason device_unpaired,
 * unless a more specific reason already ended them), and the apps hear
 * device.unpaired.
 */
class EndDeviceSessions
{
    public function __construct(
        private readonly HubSessions $sessions,
        private readonly HubEvents $events,
    ) {}

    public function handle(DeviceRevoked $event): void
    {
        $device = $event->device;

        if ($device->kind !== 'agent' || ! HubSessions::enabled()) {
            return;
        }

        $this->sessions->revokeForDevice($device, HubSession::DEVICE_UNPAIRED);

        $this->events->record('device', 'device.unpaired', $this->subFor((int) $device->user_id), (int) $device->user_id, [
            'device_uuid' => $device->uuid,
        ]);
    }

    private function subFor(int $userId): ?string
    {
        return Identity::query()->where('user_id', $userId)->value('personnel_key');
    }
}
