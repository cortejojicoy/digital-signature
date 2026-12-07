<?php

namespace Kukux\DigitalSignature\Hub\Sessions\Listeners;

use Kukux\DigitalSignature\Events\DeviceRegistered;
use Kukux\DigitalSignature\Hub\Events\HubEvents;
use Kukux\DigitalSignature\Models\Identity;

/** A computer was paired (or re-paired with new keys): device.paired, for apps that show "signs with". */
class PublishDevicePaired
{
    public function __construct(private readonly HubEvents $events) {}

    public function handle(DeviceRegistered $event): void
    {
        $device = $event->device;

        if ($device->kind !== 'agent') {
            return;
        }

        $this->events->record(
            'device',
            'device.paired',
            Identity::query()->where('user_id', $device->user_id)->value('personnel_key'),
            (int) $device->user_id,
            array_filter([
                'device_uuid' => $device->uuid,
                'device_type' => $device->device_type,
                'rebound'     => $device->wasRecentlyCreated ? null : true,
            ], fn ($v) => $v !== null),
        );
    }
}
