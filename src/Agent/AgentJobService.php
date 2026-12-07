<?php

namespace Kukux\DigitalSignature\Agent;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kukux\DigitalSignature\Contracts\Signable;
use Kukux\DigitalSignature\Events\AgentJobUpdated;
use Kukux\DigitalSignature\Exceptions\CardNotBoundException;
use Kukux\DigitalSignature\Exceptions\RfidMisconfiguredException;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\Signature;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Models\SigningDevice;
use Kukux\DigitalSignature\Security\DeviceProofVerifier;

/**
 * Signing jobs: "approve this signing on your computer".
 *
 *   createForDocument()  web     — when a signer with a paired computer signs
 *   claim()              agent   — consumes the one-time link token
 *   complete()           agent   — identity-key receipt over the document hash; a
 *                                  certificate device's certificate is rechecked first.
 *                                  A job with `rfid` also needs the tap of a card,
 *                                  folded into the signed hash (AgentCardService)
 *   reject()             agent   — the user declined, or the OS prompt was cancelled
 *   approvalFor()        server  — the completed job a signature may spend
 *   consume()            server  — spent on that signature
 *
 * Wire contract: digital-signature-agent/docs/protocol.md "Signing jobs".
 */
class AgentJobService
{
    /**
     * card_timeout: no card was tapped in time. card_unsupported: an agent
     * build without card support got a job with `rfid`. device_unpaired: the
     * computer was unpaired while the job waited (Listeners\CloseDeviceWork).
     */
    public const REJECT_REASONS = ['declined', 'os_prompt_cancelled', 'invalid_job', 'card_timeout', 'card_unsupported', 'device_unpaired'];

    /**
     * What a completed job of a purpose adds to the agent's response, say
     * the hub's "Open in browser" link for `web_session`
     * (Hub\Sessions\WebSessionHandoff). Registered by the mode's provider.
     *
     * @var array<string, Closure(AgentJob, SigningDevice): array<string, mixed>>
     */
    private static array $completions = [];

    /**
     * @param  Closure(AgentJob, SigningDevice): array<string, mixed>  $extra
     */
    public static function onComplete(string $purpose, Closure $extra): void
    {
        self::$completions[$purpose] = $extra;
    }

    /**
     * @return array{0: AgentJob, 1: string}  The job and its kukuxsign:// link.
     */
    public function createForDocument(int $userId, string $documentHash, ?Signable $signable = null): array
    {
        return $this->create($userId, 'sign_receipt', $signable?->getSignableTitle() ?: 'Document', $documentHash, [
            'signable' => $signable,
        ]);
    }

    /**
     * Any job the agent approves with its identity key.
     *
     *   sign_receipt  a document hash (above, and hub sign requests)
     *   login         hub sign-in (Hub\HubLoginService)
     *   transfer      moving a signature to a new computer (Hub\IdentityTransfer)
     *   bind_card     tapping a UPLB ID card to bind it (AgentCardService)
     *   web_session   "Open in browser" from the agent (Hub\Sessions\WebSessionHandoff)
     *
     * A bind_card job, and a sign_receipt job under
     * signature.devices.rfid.require_for_signing, needs a tap of a card.
     *
     * @param  array{signable?: ?Signable, requesting_app?: ?string, meta?: array<string, mixed>, ttl?: int}  $options
     * @return array{0: AgentJob, 1: string}  The job and its kukuxsign:// link.
     *
     * @throws CardNotBoundException  signing needs a card, and the user has none bound.
     * @throws RfidMisconfiguredException
     */
    public function create(int $userId, string $purpose, string $title, string $payloadHash, array $options = []): array
    {
        $token = AgentServer::token();
        $signable = $options['signable'] ?? null;
        $cards = app(AgentCardService::class);
        $rfid = $cards->requiresCard($purpose);

        if ($rfid) {
            $cards->assertCanRequire($userId, $purpose);
        }

        $attributes = [
            'uuid'            => (string) Str::uuid(),
            'user_id'         => $userId,
            'purpose'         => $purpose,
            'title'           => Str::limit($title, 250, '…'),
            'signable_type'   => $signable ? get_class($signable) : null,
            'signable_id'     => $signable?->getSignableId(),
            'payload_hash'    => $payloadHash,
            'nonce'           => AgentServer::token(),
            'link_token_hash' => hash('sha256', $token),
            'status'          => 'pending',
            'requesting_app'  => $options['requesting_app'] ?? null,
            'meta'            => $options['meta'] ?? null,
            'expires_at'      => now()->addSeconds((int) ($options['ttl'] ?? config('signature.devices.agent.job_ttl', 300))),
        ];

        // Written only when set, so a server without cards never touches the column.
        if ($rfid) {
            $attributes['rfid_required'] = true;
        }

        $job = AgentJob::create($attributes);

        return [$job, $this->link($job, $token)];
    }

    public function link(AgentJob $job, string $linkToken): string
    {
        return sprintf('%s://job/%s?t=%s&s=%s', AgentServer::scheme(), $job->uuid, $linkToken, AgentServer::id());
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AgentApiException
     */
    public function claim(SigningDevice $device, string $uuid, string $linkToken): array
    {
        return DB::transaction(function () use ($device, $uuid, $linkToken) {
            $job = $this->ownJob($device, $uuid);

            $this->expireIfDue($job);

            if ($job->status !== 'pending') {
                throw new AgentApiException(409, 'job_unavailable', "This signing request is {$job->status}.");
            }

            if ($job->link_token_hash === null || ! hash_equals($job->link_token_hash, hash('sha256', $linkToken))) {
                throw new AgentApiException(403, 'invalid_link_token', 'This link is not valid for that signing request.');
            }

            $job->update([
                'status'          => 'claimed',
                'device_id'       => $device->id,
                'link_token_hash' => null,          // single use
                'claimed_at'      => now(),
            ]);

            event(new AgentJobUpdated($job));

            return $this->payload($job);
        });
    }

    /**
     * What the agent receives for a claimed job. `requesting_app`, the
     * purpose's extra block (login, transfer) and `rfid` appear only when
     * set, so a standalone server's payload is exactly what it always was.
     *
     * @return array<string, mixed>
     */
    public function payload(AgentJob $job): array
    {
        $signer = $job->user;

        $payload = [
            'uuid'         => $job->uuid,
            'purpose'      => $job->purpose,
            'status'       => $job->status,
            'nonce'        => $job->nonce,
            'user_id'      => (string) $job->user_id,
            'payload_hash' => $job->payload_hash,
            'document'     => ['title' => $job->title],
            'signer'       => ['name' => (string) ($signer->name ?? $signer->email ?? '')],
            'expires_at'   => $job->expires_at->toIso8601String(),
        ];

        if (filled($job->requesting_app)) {
            $payload['requesting_app'] = ['name' => (string) $job->requesting_app];
        }

        $meta = (array) ($job->meta ?? []);

        if ($job->purpose === 'login' && isset($meta['login'])) {
            $payload['login'] = $meta['login'];
        }

        if ($job->purpose === 'transfer' && isset($meta['transfer'])) {
            $payload['transfer'] = $meta['transfer'];
        }

        if ($job->rfid_required) {
            $payload['rfid'] = app(AgentCardService::class)->jobBlock($job);
        }

        return $payload;
    }

    /**
     * @param  array{digest: string, transport: string, card_type: string}|null  $card  The tap, for a job with `rfid`;
     *                                                                                 ignored for any other job.
     *
     * @throws AgentApiException
     */
    public function complete(SigningDevice $device, string $uuid, string $proof, ?array $card = null): array
    {
        $job = AgentJob::query()->where('uuid', $uuid)->first();

        if ($job === null || (int) $job->device_id !== (int) $device->id || $job->status !== 'claimed') {
            throw new AgentApiException(409, 'job_unavailable', 'This signing request is not claimed by this computer.');
        }

        if ($this->expireIfDue($job)) {
            throw new AgentApiException(409, 'job_unavailable', 'This signing request has expired.');
        }

        // A card is checked before the proof (it is part of what was
        // signed), and bound only after it.
        $payloadHash = $job->payload_hash;
        $tap = null;

        if ($job->rfid_required) {
            $tap = $this->attempt($job, fn () => app(AgentCardService::class)->checkTap($job, $card));
            $payloadHash = AgentCardService::boundPayloadHash($job->payload_hash, $tap['digest']);
        }

        $signature = base64_decode($proof, true);
        $message = DeviceProofVerifier::message($job->purpose, $job->nonce, $job->user_id, $payloadHash);

        if ($signature === false || ! DeviceProofVerifier::verify($device->public_key, $device->algorithm, $message, $signature, 'der')) {
            throw new AgentApiException(422, 'invalid_proof', 'The signing proof did not verify.');
        }

        // An imported certificate's key counts only while the certificate
        // does: in date, and not revoked (rechecked after recheck_ttl).
        try {
            app(AgentCertificateService::class)->recheck($device);
        } catch (AgentApiException $e) {
            $job->update(['status' => 'rejected', 'reason' => $e->errorCode]);
            event(new AgentJobUpdated($job));

            throw $e;
        }

        $evidence = null;

        if ($tap !== null) {
            $cards = app(AgentCardService::class);
            $bound = $job->purpose === AgentCardService::PURPOSE
                ? $this->attempt($job, fn () => $cards->bind($job, $device, $tap))
                : $tap['card'];
            $evidence = $cards->evidence($tap, $bound);
        }

        $job->update(array_filter([
            'status'       => 'completed',
            'completed_at' => now(),
            // Evidence that outlives the device: which certificate approved it.
            'meta'         => $device->usesCertificate() ? [...(array) ($job->meta ?? []), 'certificate' => [
                'fingerprint' => $device->certificate_fingerprint,
                'subject'     => $device->certificate_subject,
                'status'      => $device->certificate_status,
            ]] : null,
        ]));

        // And which card was tapped: "Signed with UPLB ID card 63F2".
        if ($evidence !== null) {
            $job->update(['meta' => [...(array) ($job->meta ?? []), 'card' => $evidence]]);
        }

        $device->forceFill(['last_used_at' => now(), 'last_used_ip' => request()->ip()])->save();

        SignatureAudit::record(SignatureAudit::AGENT_APPROVED, [
            'subject_user_id' => $job->user_id,
            'actor_user_id'   => $job->user_id,
            'device_id'       => $device->id,
            'context'         => array_filter([
                'job'            => $job->uuid,
                'payload_hash'   => $job->payload_hash,
                'certificate'    => $device->usesCertificate() ? $device->certificate_fingerprint : null,
                'card_hint'      => $evidence['hint'] ?? null,
                'card_transport' => $evidence['transport'] ?? null,
                'card_assurance' => $evidence['assurance'] ?? null,
            ]),
        ]);

        event(new AgentJobUpdated($job));

        $extra = isset(self::$completions[$job->purpose]) ? (self::$completions[$job->purpose])($job, $device) : [];

        // The agent ignores certificate_status for now (pkcs12-key-storage-plan.md §8).
        return ($device->usesCertificate()
            ? ['status' => 'completed', 'certificate_status' => $device->certificate_status ?? 'unknown']
            : ['status' => 'completed']) + $extra;
    }

    /**
     * @throws AgentApiException
     */
    public function reject(SigningDevice $device, string $uuid, string $reason): array
    {
        $job = AgentJob::query()->where('uuid', $uuid)->first();

        if ($job === null || (int) $job->user_id !== (int) $device->user_id || ($job->device_id !== null && (int) $job->device_id !== (int) $device->id)) {
            throw new AgentApiException(404, 'job_not_found', 'Signing request not found.');
        }

        if (in_array($job->status, ['pending', 'claimed'], true)) {
            $job->update([
                'status'    => 'rejected',
                'reason'    => in_array($reason, self::REJECT_REASONS, true) ? $reason : 'declined',
                'device_id' => $job->device_id ?? $device->id,
            ]);

            event(new AgentJobUpdated($job));
        }

        return ['status' => $job->status];
    }

    /**
     * What the waiting web page polls.
     *
     * @return array<string, mixed>|null  Null when the job is not this user's.
     */
    public function webStatus(int $userId, string $uuid): ?array
    {
        $job = AgentJob::query()->where('uuid', $uuid)->where('user_id', $userId)->with('device')->first();

        if ($job === null) {
            return null;
        }

        $this->expireIfDue($job);

        return [
            'status' => $job->status,
            'reason' => $job->reason,
            'device' => $job->device ? [
                'label'      => $job->device->displayName(),
                'protection' => $job->device->protectionLabel(),
            ] : null,
        ];
    }

    /**
     * A completed, unspent approval of exactly this document, from an agent
     * that is still active.
     */
    public function approvalFor(int $userId, string $documentHash): ?AgentJob
    {
        $job = AgentJob::query()
            ->where('user_id', $userId)
            ->where('purpose', 'sign_receipt')
            ->where('status', 'completed')
            ->where('payload_hash', $documentHash)
            ->whereNull('consumed_at')
            ->where('completed_at', '>=', now()->subSeconds((int) config('signature.devices.agent.job_ttl', 300)))
            ->with('device')
            ->latest('completed_at')
            ->first();

        return $job?->device?->isActive() && $job->device->kind === 'agent' ? $job : null;
    }

    public function consume(AgentJob $job, Signature $signature): void
    {
        $job->update(['consumed_at' => now(), 'signature_id' => $signature->id]);
    }

    /**
     * Run a card check. One no second tap can fix ends the job, so the
     * waiting page stops waiting; the others leave it claimed for a retry.
     *
     * @template T
     *
     * @param  callable(): T  $check
     * @return T
     *
     * @throws AgentApiException
     */
    private function attempt(AgentJob $job, callable $check): mixed
    {
        try {
            return $check();
        } catch (AgentApiException $e) {
            if (in_array($e->errorCode, AgentCardService::TERMINAL_ERRORS, true)) {
                $job->update(['status' => 'rejected', 'reason' => $e->errorCode]);
                event(new AgentJobUpdated($job));
            }

            throw $e;
        }
    }

    /**
     * @throws AgentApiException
     */
    private function ownJob(SigningDevice $device, string $uuid): AgentJob
    {
        $job = AgentJob::query()->where('uuid', $uuid)->lockForUpdate()->first();

        if ($job === null || (int) $job->user_id !== (int) $device->user_id) {
            throw new AgentApiException(404, 'job_not_found', 'Signing request not found.');
        }

        return $job;
    }

    private function expireIfDue(AgentJob $job): bool
    {
        if (in_array($job->status, ['pending', 'claimed'], true) && $job->isExpired()) {
            $job->update(['status' => 'expired', 'link_token_hash' => null]);
            event(new AgentJobUpdated($job));
        }

        return $job->status === 'expired';
    }
}
