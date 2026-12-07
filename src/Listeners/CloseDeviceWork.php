<?php

namespace Kukux\DigitalSignature\Listeners;

use Illuminate\Support\Facades\DB;
use Kukux\DigitalSignature\Events\AgentJobUpdated;
use Kukux\DigitalSignature\Events\DeviceRevoked;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\AgentPairing;
use Kukux\DigitalSignature\Models\SigningDevice;

/**
 * A desktop agent was unpaired (from the agent, the web, an admin release,
 * an identity transfer…): close the work still waiting on it, so nothing
 * spins for a computer that's gone.
 *
 *   jobs      claimed by this computer, and the owner's pending ones when no
 *             other computer of theirs can take them, end `rejected` with
 *             reason `device_unpaired`; AgentJobUpdated fires for each, so the
 *             "approve on your computer" overlay closes
 *   pairings  an open re-pair of this computer is rejected
 *
 * A hub `transfer` job is left to expire: rejecting it would refuse the
 * transfer, which an admin can still approve once the old computer is gone.
 *
 * The bound UPLB ID card (RfidCard) is left alone: it identifies the person,
 * not the computer, and still works after pairing again.
 */
class CloseDeviceWork
{
    public const REASON = 'device_unpaired';

    public function handle(DeviceRevoked $event): void
    {
        $device = $event->device;

        if ($device->kind !== 'agent') {
            return;
        }

        $jobs = DB::transaction(function () use ($device) {
            // One computer per account, so normally nothing else can take the
            // pending ones. An account with another computer still active
            // (from before that rule) keeps them for it.
            $orphaned = ! SigningDevice::query()
                ->where('user_id', $device->user_id)
                ->where('kind', 'agent')
                ->whereKeyNot($device->id)
                ->active()
                ->exists();

            $jobs = AgentJob::query()
                ->where('user_id', $device->user_id)
                ->where('purpose', '!=', 'transfer')
                ->where('expires_at', '>', now())
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('status', 'claimed')->where('device_id', $device->id))
                    ->when($orphaned, fn ($q) => $q->orWhere('status', 'pending')))
                ->lockForUpdate()
                ->get();

            foreach ($jobs as $job) {
                $job->update(['status' => 'rejected', 'reason' => self::REASON, 'link_token_hash' => null]);
            }

            AgentPairing::query()
                ->where('replaces_device_id', $device->id)
                ->whereIn('status', ['pending', 'awaiting_confirmation'])
                ->update(['status' => 'rejected']);

            return $jobs;
        });

        foreach ($jobs as $job) {
            event(new AgentJobUpdated($job));
        }
    }
}
