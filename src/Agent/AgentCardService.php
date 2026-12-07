<?php

namespace Kukux\DigitalSignature\Agent;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Kukux\DigitalSignature\Exceptions\CardNotBoundException;
use Kukux\DigitalSignature\Exceptions\RfidMisconfiguredException;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\RfidCard;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Models\SigningDevice;
use LogicException;

/**
 * UPLB ID cards: "tap your ID to sign" (rfid-uplb-binding-plan).
 *
 *   createBindJob()  web    — a bind_card job: tap the card on the paired computer
 *   jobBlock()       agent  — the `rfid` block of a job that needs a tap
 *   checkTap()       agent  — before the proof: the card the agent sent, as far
 *                             as it can be checked without the signature
 *   bind()           agent  — after the proof of a bind_card job: the card becomes
 *                             the user's, replacing any other
 *   revoke()         web    — lost, replaced, or by an admin
 *   verifyInPerson() admin  — an officer checked the physical ID against its holder
 *
 * The agent never sends the card's UID, only
 *
 *     digest = HMAC-SHA256(salt, "kukux-rfid-v1|" || uid)       (lowercase hex)
 *
 * and folds it into the payload hash its identity key signs:
 *
 *     bound  = sha256_hex("rfid-v1|" + payload_hash + "|" + digest)
 *     message = DeviceProofVerifier::message(purpose, nonce, user_id, bound)
 *
 * The server keeps only HMAC-SHA256(pepper, digest). Jobs without a card
 * requirement are verified exactly as before.
 */
class AgentCardService
{
    public const PURPOSE = 'bind_card';

    public const TRANSPORTS = ['pcsc', 'hid_wedge'];

    public const CARD_TYPES = ['mifare_classic_1k', 'mifare_classic_4k', 'mifare_ultralight', 'iso14443_4', 'unknown'];

    /** Card errors no second tap can fix: the job is rejected with the code as its reason. */
    public const TERMINAL_ERRORS = ['card_not_bound', 'card_bound_elsewhere'];

    public function enabled(): bool
    {
        return AgentServer::enabled() && (bool) config('signature.devices.rfid.enabled', false);
    }

    public function requiredForSigning(): bool
    {
        return $this->enabled() && (bool) config('signature.devices.rfid.require_for_signing', false);
    }

    /** Whether a new job of $purpose needs a tap of a card. */
    public function requiresCard(string $purpose): bool
    {
        return match ($purpose) {
            self::PURPOSE  => true,
            'sign_receipt' => $this->requiredForSigning(),
            default        => false,
        };
    }

    /**
     * Before a job that needs a card is created: the server can send the
     * salt, and a signer has a card to tap.
     *
     * @throws RfidMisconfiguredException
     * @throws CardNotBoundException
     */
    public function assertCanRequire(int $userId, string $purpose): void
    {
        $this->assertConfigured();

        if ($purpose !== self::PURPOSE && $this->activeCard($userId) === null) {
            throw new CardNotBoundException;
        }
    }

    /**
     * @throws RfidMisconfiguredException
     */
    public function assertConfigured(): void
    {
        $this->salt();
        $this->pepper();
    }

    /**
     * The installation's salt as the agent receives it: base64url without
     * padding, for at least 16 bytes. A standard-base64 or padded value in
     * .env is accepted and normalised.
     *
     * @throws RfidMisconfiguredException
     */
    public function salt(): string
    {
        $configured = config('signature.devices.rfid.salt');

        if (! is_string($configured) || trim($configured) === '') {
            throw RfidMisconfiguredException::missing('SIGNATURE_AGENT_RFID_SALT');
        }

        $salt = rtrim(strtr(trim($configured), '+/', '-_'), '=');
        $bytes = preg_match('/^[A-Za-z0-9_-]+$/', $salt) ? base64_decode(strtr($salt, '-_', '+/'), true) : false;

        if ($bytes === false || strlen($bytes) < 16) {
            throw RfidMisconfiguredException::shortSalt();
        }

        return $salt;
    }

    /**
     * @throws RfidMisconfiguredException
     */
    public function pepper(): string
    {
        $pepper = config('signature.devices.rfid.pepper');

        if (! is_string($pepper) || $pepper === '') {
            throw RfidMisconfiguredException::missing('SIGNATURE_AGENT_RFID_PEPPER');
        }

        return $pepper;
    }

    /** @return list<string> */
    public function transports(): array
    {
        return config('signature.devices.rfid.allow_hid_wedge', false) ? ['pcsc', 'hid_wedge'] : ['pcsc'];
    }

    public function activeCard(int $userId): ?RfidCard
    {
        return RfidCard::query()->where('user_id', $userId)->active()->latest('id')->first();
    }

    /**
     * "Bind your UPLB ID card": a job whose payload hash is the server's own
     * random value, so the proof covers nothing but this tap.
     *
     * @return array{0: AgentJob, 1: string}  The job and its kukuxsign:// link.
     */
    public function createBindJob(int $userId): array
    {
        if (! $this->enabled()) {
            throw new LogicException(RfidCard::cardLabel().' cards are not enabled on this server.');
        }

        $payloadHash = hash('sha256', self::PURPOSE."|{$userId}|".AgentServer::token());

        return app(AgentJobService::class)->create($userId, self::PURPOSE, 'Bind your '.RfidCard::cardLabel().' card', $payloadHash);
    }

    /**
     * The job's `rfid` block. A bind_card job has no hint: there is no card
     * to expect yet.
     *
     * @return array{required: true, salt: string, hint?: string, transports: list<string>, label: string}
     */
    public function jobBlock(AgentJob $job): array
    {
        $block = ['required' => true, 'salt' => $this->salt()];

        if ($job->purpose !== self::PURPOSE && ($card = $this->activeCard((int) $job->user_id)) !== null) {
            $block['hint'] = $card->hint;
        }

        $block['transports'] = $this->transports();
        $block['label'] = RfidCard::cardLabel();

        return $block;
    }

    /** "63F2": what people see of a card. */
    public static function hint(string $digest): string
    {
        return strtoupper(substr($digest, 0, 4));
    }

    /** The job's payload hash with the card digest folded in, as the agent signs it. */
    public static function boundPayloadHash(string $payloadHash, string $digest): string
    {
        return hash('sha256', "rfid-v1|{$payloadHash}|{$digest}");
    }

    /** What the database keeps instead of the digest. */
    public function digestHmac(string $digest): string
    {
        return hash_hmac('sha256', $digest, $this->pepper());
    }

    /**
     * Before the proof is checked: the tap must be there, from an allowed
     * reader, and, for anything but binding, be the user's active card.
     *
     * @param  array{digest: string, transport: string, card_type: string}|null  $card  Validated by the controller.
     * @return array{digest: string, transport: string, card_type: string, hint: string, card: ?RfidCard}
     *
     * @throws AgentApiException
     */
    public function checkTap(AgentJob $job, ?array $card): array
    {
        if ($card === null) {
            throw new AgentApiException(422, 'card_required', 'Tap your '.RfidCard::cardLabel().' to approve this request.');
        }

        if (! in_array($card['transport'], $this->transports(), true)) {
            throw new AgentApiException(422, 'card_transport_refused', 'This server needs a PC/SC card reader. Keyboard-type readers are not accepted.');
        }

        $tap = $card + ['hint' => self::hint($card['digest']), 'card' => null];

        if ($job->purpose === self::PURPOSE) {
            return $tap;
        }

        $bound = $this->activeCard((int) $job->user_id);

        if ($bound === null) {
            throw new AgentApiException(409, 'card_not_bound', sprintf('No %1$s is bound to your signature. Bind your %1$s first.', RfidCard::cardLabel()));
        }

        if (! hash_equals($bound->digest_hmac, $this->digestHmac($card['digest']))) {
            throw new AgentApiException(422, 'card_mismatch', 'This is not the '.RfidCard::cardLabel().' bound to your signature.');
        }

        $tap['card'] = $bound;

        return $tap;
    }

    /**
     * After a bind_card job's proof verified: the tapped card becomes the
     * user's active card. A card that was ever bound to another account,
     * even one revoked since, stays theirs. The user's previous card is
     * revoked as replaced; a card of theirs revoked earlier comes back.
     *
     * @param  array{digest: string, transport: string, card_type: string, hint: string}  $tap  From checkTap().
     *
     * @throws AgentApiException  409 card_bound_elsewhere
     */
    public function bind(AgentJob $job, SigningDevice $device, array $tap): RfidCard
    {
        $userId = (int) $job->user_id;
        $hmac = $this->digestHmac($tap['digest']);

        try {
            [$card, $replaced, $reactivated] = DB::transaction(function () use ($userId, $hmac, $device, $tap) {
                $existing = RfidCard::query()->where('digest_hmac', $hmac)->lockForUpdate()->first();

                if ($existing !== null && (int) $existing->user_id !== $userId) {
                    throw $this->boundElsewhere();
                }

                $current = RfidCard::query()->where('user_id', $userId)->active()->lockForUpdate()->first();

                // The card already bound: only where and how it was read changes.
                if ($current !== null && $existing !== null && $current->is($existing)) {
                    $current->update(['transport' => $tap['transport'], 'card_type' => $tap['card_type'], 'device_id' => $device->id]);

                    return [$current, null, false];
                }

                if ($current !== null) {
                    $current->update(['revoked_at' => now(), 'revoked_reason' => 'replaced']);
                }

                $attributes = [
                    'hint'           => $tap['hint'],
                    'card_type'      => $tap['card_type'],
                    'transport'      => $tap['transport'],
                    'device_id'      => $device->id,
                    'assurance'      => RfidCard::ASSURANCE_SELF,
                    'verified_by'    => null,
                    'verified_at'    => null,
                    'bound_at'       => now(),
                    'revoked_at'     => null,
                    'revoked_reason' => null,
                ];

                if ($existing !== null) {
                    $existing->update($attributes);

                    return [$existing, $current, true];
                }

                return [RfidCard::create(['user_id' => $userId, 'digest_hmac' => $hmac] + $attributes), $current, false];
            });
        } catch (UniqueConstraintViolationException) {
            // Another account bound the same card in the same moment.
            throw $this->boundElsewhere();
        }

        if ($replaced !== null) {
            $this->audit(SignatureAudit::RFID_REVOKED, $replaced, $userId, $device->id, ['reason' => 'replaced']);
        }

        $this->audit(SignatureAudit::RFID_BOUND, $card, $userId, $device->id, array_filter([
            'job'         => $job->uuid,
            'card_type'   => $card->card_type,
            'replaced'    => $replaced?->hint,
            'reactivated' => $reactivated ?: null,
        ]));

        return $card;
    }

    public function revoke(RfidCard $card, string $reason, ?int $actorId = null): void
    {
        if ($card->isRevoked()) {
            return;
        }

        $card->update(['revoked_at' => now(), 'revoked_reason' => substr($reason, 0, 32)]);

        $this->audit(SignatureAudit::RFID_REVOKED, $card, $actorId ?? (auth()->id() === null ? null : (int) auth()->id()), null, ['reason' => $reason]);
    }

    /**
     * An authorised officer checked the physical ID against its holder.
     *
     * @throws InvalidArgumentException  for a revoked card, or the officer's own.
     */
    public function verifyInPerson(RfidCard $card, int $officerId): void
    {
        if ($card->isRevoked()) {
            throw new InvalidArgumentException('A revoked card cannot be verified.');
        }

        if ((int) $card->user_id === $officerId) {
            throw new InvalidArgumentException('Someone else has to verify your own '.RfidCard::cardLabel().'.');
        }

        $card->update([
            'assurance'   => RfidCard::ASSURANCE_IN_PERSON,
            'verified_by' => $officerId,
            'verified_at' => now(),
        ]);

        $this->audit(SignatureAudit::RFID_VERIFIED, $card, $officerId, null, []);
    }

    /**
     * What a completed job keeps, and its audit row shows: the card, never
     * its digest.
     *
     * @param  array{transport: string, card_type: string, hint: string}  $tap
     * @return array{hint: string, transport: string, card_type: string, assurance: string}
     */
    public function evidence(array $tap, ?RfidCard $card): array
    {
        return [
            'hint'      => $card->hint ?? $tap['hint'],
            'transport' => $tap['transport'],
            'card_type' => $tap['card_type'],
            'assurance' => (string) ($card->assurance ?? RfidCard::ASSURANCE_SELF),
        ];
    }

    private function boundElsewhere(): AgentApiException
    {
        return new AgentApiException(409, 'card_bound_elsewhere', 'This '.RfidCard::cardLabel().' is already bound to another account.');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function audit(string $event, RfidCard $card, ?int $actorId, ?int $deviceId, array $context): void
    {
        SignatureAudit::record($event, array_filter([
            'subject_user_id' => (int) $card->user_id,
            'actor_user_id'   => $actorId,
            'device_id'       => $deviceId,
            'context'         => [
                'card_hint'      => $card->hint,
                'card_transport' => $card->transport,
                'card_assurance' => $card->assurance,
            ] + $context,
        ], fn ($value) => $value !== null));
    }
}
