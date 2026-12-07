<?php

namespace Kukux\DigitalSignature\Filament\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Kukux\DigitalSignature\Agent\AgentCardService;
use Kukux\DigitalSignature\Agent\AgentJobService;
use Kukux\DigitalSignature\Agent\AgentPairingService;
use Kukux\DigitalSignature\Agent\AgentServer;
use Kukux\DigitalSignature\Enums\DeviceType;
use Kukux\DigitalSignature\Exceptions\AgentApprovalRequiredException;
use Kukux\DigitalSignature\Exceptions\RfidMisconfiguredException;
use Kukux\DigitalSignature\Exceptions\UnregisteredDeviceException;
use Kukux\DigitalSignature\Models\AgentPairing;
use Kukux\DigitalSignature\Models\RfidCard;
use Kukux\DigitalSignature\Models\SigningDevice;
use Kukux\DigitalSignature\Security\DeviceRegistry;
use Kukux\DigitalSignature\Support\FeatureAccess;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * "My signing devices": the browsers and computers that can sign as the
 * signed-in user, where a desktop agent is paired, and the UPLB ID card
 * bound to their signature (when signature.devices.rfid is on).
 *
 * A plain Livewire component rather than a Filament page, so it renders the
 * same on Filament 3, 4 and 5 — it is mounted in the launcher's Devices tab
 * and in the Signatures page's "Signing devices" modal.
 *
 * Every query is scoped to auth()->id(); a uuid from someone else's list
 * simply matches nothing.
 *
 * While the account has an active computer the view polls every 15 s
 * (`.visible`: not in a hidden tab or a closed drawer), so an unpair made in
 * the agent or by an admin shows without a reload. A host that broadcasts
 * can refresh it at once with the `signature-devices-changed` event.
 */
class SigningDevices extends Component
{
    /** The pairing in progress, if any. */
    public ?string $pairingUuid = null;

    /** Shown once, on start. Only its hash is stored. */
    public ?string $userCode = null;

    public ?string $pairLink = null;

    /** The owner's pick in the confirm prompt; starts as what the agent detected. */
    public ?string $pairDeviceType = null;

    /** The bind_card job in progress, if any (AgentCardService). */
    public ?string $bindJobUuid = null;

    public ?string $bindLink = null;

    public ?string $renaming = null;

    public string $renameLabel = '';

    public ?string $flash = null;

    public ?string $error = null;

    /**
     * The active computers at the last render, by uuid: one revoked since
     * (from the agent, another tab, an admin) is announced, not just dropped.
     *
     * @var list<string>
     */
    public array $watchedComputers = [];

    public function mount(): void
    {
        $this->watchedComputers = $this->activeComputers()->pluck('uuid')->all();
    }

    /** Livewire.dispatch('signature-devices-changed'): a host's broadcast listener. */
    #[On('signature-devices-changed')]
    public function refreshDevices(): void
    {
        // Nothing to do: the re-render reads the devices again.
    }

    // ── Pairing ──────────────────────────────────────────────────────────────

    public function startPairing(AgentPairingService $pairings): void
    {
        $this->resetMessages();

        if (! AgentServer::enabled()) {
            $this->error = 'Desktop agent pairing is not enabled on this server.';

            return;
        }

        if (! FeatureAccess::allows(FeatureAccess::DESKTOP_AGENT)) {
            $this->error = 'Desktop agent pairing is turned on for selected people only. Ask an administrator if you need it.';

            return;
        }

        $started = $pairings->start($this->userId());

        $this->pairingUuid = $started['pairing']->uuid;
        $this->userCode = $started['user_code'];
        $this->pairLink = $started['link'];
    }

    /** wire:poll while pairing: notices the agent's claim, or the code expiring. */
    public function refreshPairing(): void
    {
        $pairing = $this->pairing();

        if ($pairing === null) {
            $this->clearPairing();

            return;
        }

        if (in_array($pairing->status, ['pending', 'awaiting_confirmation'], true) && $pairing->isExpired()) {
            $pairing->update(['status' => 'expired']);
            $this->clearPairing();
            $this->error = 'The pairing code expired. Start again to get a new one.';

            return;
        }

        if ($pairing->status === 'awaiting_confirmation' && $this->pairDeviceType === null) {
            $this->pairDeviceType = app(AgentPairingService::class)->describeClaim($pairing)['device_type'] ?? null;
        }
    }

    public function confirmPairing(AgentPairingService $pairings): void
    {
        $this->resetMessages();
        $pairing = $this->pairing();

        if ($pairing === null) {
            return;
        }

        try {
            $device = $pairings->confirm($pairing, $this->userId(), $this->pairDeviceType);
        } catch (InvalidArgumentException|UnregisteredDeviceException $e) {
            $this->error = $e->getMessage();
            $this->clearPairing();

            return;
        }

        $this->clearPairing();
        // A computer this replaced isn't news; the flash below says what happened.
        $this->watchedComputers = $this->activeComputers()->pluck('uuid')->all();
        $this->flash = ! $device->wasRecentlyCreated
            ? "Re-paired {$device->displayName()} with new keys. Its old keys no longer work."
            : "Paired {$device->displayName()}. Signatures you approve on it will show it as the device.";
    }

    public function rejectPairing(AgentPairingService $pairings): void
    {
        if ($pairing = $this->pairing()) {
            $pairings->reject($pairing, $this->userId());
        }

        $this->clearPairing();
    }

    // ── UPLB ID card ─────────────────────────────────────────────────────────

    /**
     * Bind (or replace) the card: a bind_card job on the paired computer,
     * opened and waited on by the same overlay as a signing approval.
     */
    public function startCardBinding(AgentCardService $cards): void
    {
        $this->resetMessages();
        $label = RfidCard::cardLabel();

        if (! $cards->enabled() || ! FeatureAccess::allows(FeatureAccess::DESKTOP_AGENT)) {
            $this->error = "{$label} cards are not enabled for you on this server.";

            return;
        }

        $computer = SigningDevice::query()
            ->where('user_id', $this->userId())
            ->where('kind', 'agent')
            ->active()
            ->latest('last_used_at')
            ->first();

        if ($computer === null) {
            $this->error = "Pair Kukux Sign Agent first: your {$label} is read by the card reader on your paired computer.";

            return;
        }

        try {
            [$job, $link] = $cards->createBindJob($this->userId());
        } catch (RfidMisconfiguredException $e) {
            report($e);
            $this->error = "{$label} cards are not set up correctly on this server. Ask an administrator.";

            return;
        }

        $this->bindJobUuid = $job->uuid;
        $this->bindLink = $link;

        $approval = new AgentApprovalRequiredException($job, $link, $computer, canSkip: false);
        $this->dispatch('kukux-signature:agent-approval', ...$approval->livewireEvent($this->getId(), 'refreshCardBinding'));
    }

    /** wire:poll while binding, and the overlay's callback once it's approved. */
    public function refreshCardBinding(AgentJobService $jobs, AgentCardService $cards): void
    {
        if ($this->bindJobUuid === null) {
            return;
        }

        $status = $jobs->webStatus($this->userId(), $this->bindJobUuid);
        $label = RfidCard::cardLabel();

        if ($status === null || in_array($status['status'], ['pending', 'claimed'], true)) {
            if ($status === null) {
                $this->clearCardBinding();
            }

            return;
        }

        $this->clearCardBinding();

        if ($status['status'] === 'completed') {
            $card = $cards->activeCard($this->userId());
            $this->flash = $card ? "Bound your {$label}, {$card->label()}." : "Bound your {$label}.";

            return;
        }

        $this->error = match (true) {
            $status['status'] === 'expired'               => 'No card was tapped in time. Plug in your card reader, then try again.',
            $status['reason'] === 'card_bound_elsewhere'  => "That {$label} is already bound to another account. If it's yours, ask an administrator.",
            $status['reason'] === 'card_timeout'          => 'No card was tapped in time. Plug in your card reader, then try again.',
            $status['reason'] === 'card_unsupported'      => 'This version of Kukux Sign Agent cannot read cards. Update it, then try again.',
            $status['reason'] === 'os_prompt_cancelled'   => "The Touch ID / Windows Hello prompt was cancelled. No {$label} was bound.",
            $status['reason'] === 'device_unpaired'       => "Your computer was unpaired. Pair it again to bind your {$label}.",
            default                                       => "Declined on your computer. No {$label} was bound.",
        };
    }

    public function cancelCardBinding(): void
    {
        $this->clearCardBinding();
    }

    /** "I lost my ID": the card stops counting for this account. */
    public function revokeCard(AgentCardService $cards): void
    {
        $this->resetMessages();

        if ($cards->enabled() && ($card = $cards->activeCard($this->userId())) !== null) {
            $cards->revoke($card, 'lost', $this->userId());
            $this->flash = RfidCard::cardLabel()." {$card->label()} no longer counts for your signature.";
        }
    }

    // ── Devices ──────────────────────────────────────────────────────────────

    public function startRename(string $uuid): void
    {
        $device = $this->ownDevice($uuid);

        $this->renaming = $device?->uuid;
        $this->renameLabel = $device?->displayName() ?? '';
    }

    public function saveRename(DeviceRegistry $registry): void
    {
        if ($device = $this->ownDevice((string) $this->renaming)) {
            $registry->rename($device, $this->renameLabel);
        }

        $this->renaming = null;
        $this->renameLabel = '';
    }

    public function cancelRename(): void
    {
        $this->renaming = null;
        $this->renameLabel = '';
    }

    public function revoke(AgentPairingService $pairings, string $uuid): void
    {
        $this->resetMessages();

        if ($device = $this->ownDevice($uuid)) {
            // A computer records agent.unpaired (source web); a browser key is just revoked.
            $pairings->unpairFromWeb($device);
            $this->flash = "{$device->displayName()} can no longer sign as you.";
            // Said here, so render() doesn't announce it again.
            $this->watchedComputers = array_values(array_diff($this->watchedComputers, [$device->uuid]));
        }
    }

    // ── Render ───────────────────────────────────────────────────────────────

    public function render(): View
    {
        $pairing = $this->pairing();
        $registry = app(DeviceRegistry::class);
        $key = $registry->verifiedKey($this->userId());

        $devices = $this->devices();
        $cards = app(AgentCardService::class);
        // Only queried when on: an install that never re-ran the migration has no table.
        $cardsEnabled = $cards->enabled();

        // One computer per account: the agent devices that keep it from pairing another.
        $computers = $devices->where('kind', 'agent')->where('status', 'active')->values();
        $this->noticeUnpaired($devices, $computers);

        return view('signature::filament.livewire.signing-devices', [
            'devices'      => $devices,
            'computers'    => $computers,
            'pairing'      => $pairing,
            'claim'        => $pairing ? app(AgentPairingService::class)->describeClaim($pairing) : null,
            'agentEnabled' => AgentServer::enabled(),
            'agentAllowed' => FeatureAccess::allows(FeatureAccess::DESKTOP_AGENT),
            'downloadUrl'  => config('signature.devices.agent.download_url'),
            'thisBrowser'  => $key['fingerprint'] ?? null,
            'deviceTypes'  => DeviceType::grouped(),
            'vmBlocked'    => AgentPairingService::blocks(DeviceType::VirtualMachine, true),
            'cardsEnabled' => $cardsEnabled,
            'card'         => $cardsEnabled ? $cards->activeCard($this->userId()) : null,
            'cardRequired' => $cards->requiredForSigning(),
            'cardLabel'    => RfidCard::cardLabel(),
        ]);
    }

    /**
     * @return Collection<int, SigningDevice>
     */
    protected function devices(): Collection
    {
        return SigningDevice::query()
            ->where('user_id', $this->userId())
            ->orderByRaw("case when status = 'active' then 0 when status = 'pending' then 1 else 2 end")
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return Collection<int, SigningDevice>
     */
    protected function activeComputers(): Collection
    {
        return SigningDevice::query()
            ->where('user_id', $this->userId())
            ->where('kind', 'agent')
            ->active()
            ->get(['id', 'uuid']);
    }

    /**
     * "MacBook Pro was unpaired": a computer that was active at the last
     * render and is revoked now.
     *
     * @param  Collection<int, SigningDevice>  $devices
     * @param  Collection<int, SigningDevice>  $computers  the active ones
     */
    protected function noticeUnpaired(Collection $devices, Collection $computers): void
    {
        $gone = array_diff($this->watchedComputers, $computers->pluck('uuid')->all());

        if ($gone !== []) {
            $names = $devices
                ->whereIn('uuid', $gone)
                ->where('status', 'revoked')
                ->map(fn (SigningDevice $device) => $device->displayName());

            if ($names->isNotEmpty()) {
                $this->flash = $names->count() === 1
                    ? "{$names->first()} was unpaired. Pair it again to sign from it."
                    : $names->join(', ', ' and ').' were unpaired. Pair a computer again to sign from it.';
            }
        }

        $this->watchedComputers = $computers->pluck('uuid')->all();
    }

    protected function pairing(): ?AgentPairing
    {
        return $this->pairingUuid === null ? null : AgentPairing::query()
            ->where('uuid', $this->pairingUuid)
            ->where('user_id', $this->userId())
            ->whereIn('status', ['pending', 'awaiting_confirmation'])
            ->first();
    }

    protected function ownDevice(string $uuid): ?SigningDevice
    {
        return SigningDevice::query()->where('uuid', $uuid)->where('user_id', $this->userId())->first();
    }

    protected function clearPairing(): void
    {
        $this->pairingUuid = null;
        $this->userCode = null;
        $this->pairLink = null;
        $this->pairDeviceType = null;
    }

    protected function clearCardBinding(): void
    {
        $this->bindJobUuid = null;
        $this->bindLink = null;
    }

    protected function resetMessages(): void
    {
        $this->flash = null;
        $this->error = null;
    }

    protected function userId(): int
    {
        $userId = auth()->id();

        abort_unless($userId, 401);

        return (int) $userId;
    }
}
