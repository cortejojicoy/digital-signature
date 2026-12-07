<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Kukux\DigitalSignature\Agent\AgentCardService;
use Kukux\DigitalSignature\Agent\AgentJobService;
use Kukux\DigitalSignature\Agent\AgentPairingService;
use Kukux\DigitalSignature\Contracts\Signable;
use Kukux\DigitalSignature\Exceptions\AgentApprovalRequiredException;
use Kukux\DigitalSignature\Exceptions\CardNotBoundException;
use Kukux\DigitalSignature\Exceptions\RfidMisconfiguredException;
use Kukux\DigitalSignature\Filament\Livewire\SigningDevices;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\AgentPairing;
use Kukux\DigitalSignature\Models\RfidCard;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Security\DeviceProofVerifier;
use Kukux\DigitalSignature\Services\SignatureManager;
use Kukux\DigitalSignature\Tests\Support\TestUser;
use Livewire\Livewire;

/*
 * UPLB ID cards (rfid-uplb-binding-plan), driven the way the agent drives
 * them: the card digest is computed here as the agent's native module does,
 * folded into the payload hash, and signed with the identity key.
 */

const CARD_AGENT_VERSION = '1.0.0';

/** Bytes 0x00..0x1f, base64url: the salt of the shared test vectors. */
function cardVectorSalt(): string
{
    return rtrim(strtr(base64_encode(implode('', array_map('chr', range(0, 31)))), '+/', '-_'), '=');
}

/** What the agent computes from a tapped card: HMAC-SHA256(salt, "kukux-rfid-v1|" || uid). */
function cardDigest(string $uidHex, ?string $salt = null): string
{
    $key = base64_decode(strtr($salt ?? cardVectorSalt(), '-_', '+/'));

    return hash_hmac('sha256', 'kukux-rfid-v1|'.hex2bin($uidHex), $key);
}

const CARD_UID = '04a22b5a1c3d80';
const OTHER_UID = '04b33c6b2d4e91';

function cardKey(): array
{
    $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

    return ['private' => $private, 'spki' => preg_replace('/-----[A-Z ]+-----|\s+/', '', openssl_pkey_get_details($private)['key'])];
}

function cardSign(array $key, string $message): string
{
    openssl_sign($message, $der, $key['private'], OPENSSL_ALGO_SHA256);

    return base64_encode($der);
}

function cardPost($test, string $path, array $body): TestResponse
{
    return $test->call('POST', $path, [], [], [], [
        'CONTENT_TYPE'         => 'application/json',
        'HTTP_ACCEPT'          => 'application/json',
        'HTTP_X_AGENT_VERSION' => CARD_AGENT_VERSION,
    ], json_encode($body));
}

/** An authenticated agent call: bearer token + session-key request proof. */
function cardCall($test, array $agent, string $path, array $body): TestResponse
{
    $raw = json_encode($body);
    $timestamp = (string) now()->getTimestamp();
    $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    $payload = hash('sha256', "POST|{$path}|{$raw}|{$timestamp}");

    return $test->call('POST', $path, [], [], [], [
        'CONTENT_TYPE'           => 'application/json',
        'HTTP_ACCEPT'            => 'application/json',
        'HTTP_X_AGENT_VERSION'   => CARD_AGENT_VERSION,
        'HTTP_AUTHORIZATION'     => 'Bearer '.$agent['token'],
        'HTTP_X_AGENT_TIMESTAMP' => $timestamp,
        'HTTP_X_AGENT_NONCE'     => $nonce,
        'HTTP_X_AGENT_PROOF'     => cardSign($agent['session'], DeviceProofVerifier::message('request', $nonce, $agent['user_id'], $payload)),
    ], $raw);
}

function cardUser(int $id = 42, string $name = 'Juan dela Cruz'): TestUser
{
    $user = TestUser::create(['id' => $id, 'name' => $name, 'email' => "card{$id}@example.test"]);
    Auth::login($user);

    return $user;
}

/** Pair a computer for $user: web start, agent lookup and claim, web confirm, agent poll. */
function cardPair($test, TestUser $user): array
{
    [$identity, $session] = [cardKey(), cardKey()];
    $code = app(AgentPairingService::class)->start($user->id)['user_code'];
    $lookup = cardPost($test, '/signature/agent/pairings/lookup', ['user_code' => $code])->assertOk()->json();
    $bound = hash('sha256', base64_decode($identity['spki']).base64_decode($session['spki']));

    $claim = cardPost($test, "/signature/agent/pairings/{$lookup['pairing']}/claim", [
        'user_code' => $code, 'algorithm' => 'ES256',
        'identity_public_key' => $identity['spki'], 'session_public_key' => $session['spki'],
        'protection' => 'secure_enclave', 'user_presence' => true, 'attestation' => null,
        'device' => [
            'platform' => 'macos', 'os_version' => '15.1.0', 'model' => 'MacBook Pro', 'form_factor' => 'laptop',
            'label' => "Mac of {$user->id}", 'hardware_id_hash' => hash('sha256', "hw-{$user->id}"),
        ],
        'agent_version' => CARD_AGENT_VERSION,
        'proof' => cardSign($identity, DeviceProofVerifier::message('register_agent', $lookup['nonce'], $lookup['user_id'], $bound)),
    ])->assertOk()->json();

    $device = app(AgentPairingService::class)->confirm(AgentPairing::where('uuid', $lookup['pairing'])->firstOrFail(), $user->id);
    $poll = cardPost($test, "/signature/agent/pairings/{$lookup['pairing']}/poll", ['poll_secret' => $claim['poll_secret']])->assertOk()->json();

    return ['identity' => $identity, 'session' => $session, 'token' => $poll['token'], 'user_id' => $lookup['user_id'], 'device' => $device];
}

/** Claim the job behind a kukuxsign:// link; the job JSON the agent receives. */
function cardClaim($test, array $agent, string $link): array
{
    $parts = parse_url($link);
    parse_str($parts['query'], $query);
    $uuid = ltrim($parts['path'], '/');

    return cardCall($test, $agent, "/signature/agent/jobs/{$uuid}/claim", ['link_token' => $query['t']])->assertOk()->json();
}

/**
 * Complete a claimed job as the agent does: with a card, the identity key
 * signs the payload hash with the digest folded in.
 */
function cardComplete($test, array $agent, array $job, ?string $digest, array $card = [], ?string $signedDigest = null): TestResponse
{
    $signedDigest ??= $digest;
    $payloadHash = $signedDigest === null ? $job['payload_hash'] : hash('sha256', "rfid-v1|{$job['payload_hash']}|{$signedDigest}");

    return cardCall($test, $agent, "/signature/agent/jobs/{$job['uuid']}/complete", array_filter([
        'proof' => cardSign($agent['identity'], DeviceProofVerifier::message($job['purpose'], $job['nonce'], $job['user_id'], $payloadHash)),
        'card'  => $digest === null ? null : $card + ['digest' => $digest, 'transport' => 'pcsc', 'card_type' => 'mifare_classic_1k'],
    ]));
}

/** Bind the card with $uid to $user through the whole flow; the completion response. */
function cardBind($test, array $agent, TestUser $user, string $uid = CARD_UID): TestResponse
{
    [, $link] = app(AgentCardService::class)->createBindJob($user->id);

    return cardComplete($test, $agent, cardClaim($test, $agent, $link), cardDigest($uid));
}

function cardDocument(): Signable
{
    Storage::disk('testing')->put('documents/card.pdf', minimalPdf());

    return new class extends Model implements Signable
    {
        protected $table = 'reports';

        public function getSignableTitle(): string
        {
            return 'Purchase Request 12';
        }

        public function getSignablePdfPath(): string
        {
            return 'documents/card.pdf';
        }

        public function getSignableId(): int|string
        {
            return 12;
        }
    };
}

/** Sign a document as the user; the approval the server asks for. */
function cardApproval(TestUser $user, $primary): AgentApprovalRequiredException
{
    try {
        app()->forgetScopedInstances();
        app(SignatureManager::class)->storeForDocument($primary, $user->id, cardDocument());
    } catch (AgentApprovalRequiredException $e) {
        return $e;
    }

    throw new RuntimeException('Expected the server to ask for agent approval.');
}

beforeEach(function () {
    config([
        'signature.devices.agent.enabled' => true,
        'signature.devices.rfid.enabled'  => true,
        'signature.devices.rfid.salt'     => cardVectorSalt(),
        'signature.devices.rfid.pepper'   => 'test-pepper',
    ]);
    Storage::fake('testing');
    Notification::fake();
});

describe('card digest vectors (shared with the agent)', function () {

    it('computes the digest, hint, bound payload hash and stored HMAC byte for byte', function () {
        $digest = cardDigest(CARD_UID);
        $cards = app(AgentCardService::class);

        expect($digest)->toBe('63f256422739a0238dca8d496b4cf6c1d3fef52cc2b972c14c7467dd281c7171')
            ->and(AgentCardService::hint($digest))->toBe('63F2')
            ->and(AgentCardService::boundPayloadHash('9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08', $digest))
            ->toBe('3b2132649c5e416e8e5cb1aad3dfb32b5406936485397aad4ddb53d6b26c0e88')
            ->and($cards->digestHmac($digest))->toBe('02e0a71430c526cbbf5847a7e5c7525cdcc7e900a30ecb9666b5cafe8df0b6a3')
            ->and(base64_decode(strtr($cards->salt(), '-_', '+/')))->toBe(implode('', array_map('chr', range(0, 31))));
    });
});

describe('configuration', function () {

    it('refuses to create a card job without a salt or pepper, or with a short salt', function () {
        $user = cardUser();

        config(['signature.devices.rfid.salt' => null]);
        expect(fn () => app(AgentCardService::class)->createBindJob($user->id))->toThrow(RfidMisconfiguredException::class, 'SIGNATURE_AGENT_RFID_SALT');

        config(['signature.devices.rfid.salt' => rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '=')]);
        expect(fn () => app(AgentCardService::class)->createBindJob($user->id))->toThrow(RfidMisconfiguredException::class, 'at least 16');

        config(['signature.devices.rfid.salt' => cardVectorSalt(), 'signature.devices.rfid.pepper' => '']);
        expect(fn () => app(AgentCardService::class)->createBindJob($user->id))->toThrow(RfidMisconfiguredException::class, 'SIGNATURE_AGENT_RFID_PEPPER');

        expect(AgentJob::count())->toBe(0);
    });

    it('normalises a padded standard-base64 salt to base64url', function () {
        config(['signature.devices.rfid.salt' => base64_encode(str_repeat("\xfb\xff", 16))]);

        expect(app(AgentCardService::class)->salt())->toBe(rtrim(strtr(base64_encode(str_repeat("\xfb\xff", 16)), '+/', '-_'), '='));
    });
});

describe('binding a card', function () {

    it('sends a bind_card job with an rfid block and no hint, then binds the tapped card', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        [$created, $link] = app(AgentCardService::class)->createBindJob($user->id);

        $job = cardClaim($this, $agent, $link);

        expect($job['purpose'])->toBe('bind_card')
            ->and($job['payload_hash'])->toMatch('/^[0-9a-f]{64}$/')
            ->and($job['document']['title'])->toBe('Bind your UPLB ID card')
            ->and($job['signer']['name'])->toBe('Juan dela Cruz')
            ->and($job['rfid'])->toBe(['required' => true, 'salt' => cardVectorSalt(), 'transports' => ['pcsc'], 'label' => 'UPLB ID']);

        cardComplete($this, $agent, $job, cardDigest(CARD_UID))->assertOk()->assertJson(['status' => 'completed']);

        $card = RfidCard::sole();

        expect($card->user_id)->toBe($user->id)
            ->and($card->digest_hmac)->toBe('02e0a71430c526cbbf5847a7e5c7525cdcc7e900a30ecb9666b5cafe8df0b6a3')
            ->and($card->hint)->toBe('63F2')
            ->and($card->card_type)->toBe('mifare_classic_1k')
            ->and($card->transport)->toBe('pcsc')
            ->and($card->assurance)->toBe('self')
            ->and($card->device_id)->toBe($agent['device']->id)
            ->and($card->bound_at)->not->toBeNull()
            ->and($created->fresh()->status)->toBe('completed')
            ->and($created->fresh()->meta['card'])->toBe(['hint' => '63F2', 'transport' => 'pcsc', 'card_type' => 'mifare_classic_1k', 'assurance' => 'self'])
            ->and(SignatureAudit::where('event', SignatureAudit::RFID_BOUND)->sole()->context['card_hint'])->toBe('63F2');

        // The digest itself is stored nowhere.
        foreach (['digital_signature_rfid_cards', 'digital_signature_agent_jobs', 'digital_signature_audits'] as $table) {
            expect(json_encode(DB::table($table)->get()))->not->toContain(cardDigest(CARD_UID));
        }
    });

    it('verifies the proof against the bound payload hash', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        [, $link] = app(AgentCardService::class)->createBindJob($user->id);
        $job = cardClaim($this, $agent, $link);

        // Signed without the card folded in, or over another card's digest.
        cardCall($this, $agent, "/signature/agent/jobs/{$job['uuid']}/complete", [
            'proof' => cardSign($agent['identity'], DeviceProofVerifier::message('bind_card', $job['nonce'], $job['user_id'], $job['payload_hash'])),
            'card'  => ['digest' => cardDigest(CARD_UID), 'transport' => 'pcsc', 'card_type' => 'unknown'],
        ])->assertStatus(422)->assertJsonPath('error.code', 'invalid_proof');

        cardComplete($this, $agent, $job, cardDigest(CARD_UID), [], cardDigest(OTHER_UID))
            ->assertStatus(422)->assertJsonPath('error.code', 'invalid_proof');

        expect(RfidCard::count())->toBe(0);

        cardComplete($this, $agent, $job, cardDigest(CARD_UID))->assertOk();
    });

    it('refuses a card bound to another account, even a revoked binding, and ends the job', function () {
        $other = cardUser(43, 'Maria Santos');
        cardBind($this, cardPair($this, $other), $other)->assertOk();
        app(AgentCardService::class)->revoke(RfidCard::sole(), 'lost');

        $user = cardUser(42);
        $agent = cardPair($this, $user);
        [$created, $link] = app(AgentCardService::class)->createBindJob($user->id);

        cardComplete($this, $agent, cardClaim($this, $agent, $link), cardDigest(CARD_UID))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'card_bound_elsewhere');

        expect(RfidCard::where('user_id', $user->id)->count())->toBe(0)
            ->and($created->fresh()->status)->toBe('rejected')
            ->and($created->fresh()->reason)->toBe('card_bound_elsewhere');

        $this->getJson(route('signature.agent.web.job', $created->uuid))->assertJsonPath('reason', 'card_bound_elsewhere');
    });

    it('revokes the previous card as replaced, and reactivates a card bound before', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);

        cardBind($this, $agent, $user, CARD_UID)->assertOk();
        $first = RfidCard::sole();

        cardBind($this, $agent, $user, OTHER_UID)->assertOk();

        expect($first->fresh()->revoked_reason)->toBe('replaced')
            ->and(app(AgentCardService::class)->activeCard($user->id)->hint)->toBe(AgentCardService::hint(cardDigest(OTHER_UID)));

        TestUser::create(['id' => 7, 'name' => 'Records Officer', 'email' => 'officer@example.test']);
        app(AgentCardService::class)->verifyInPerson(app(AgentCardService::class)->activeCard($user->id), 7);
        cardBind($this, $agent, $user, CARD_UID)->assertOk();

        $active = app(AgentCardService::class)->activeCard($user->id);

        expect(RfidCard::count())->toBe(2)
            ->and($active->id)->toBe($first->id)
            ->and($active->revoked_at)->toBeNull()
            ->and($active->revoked_reason)->toBeNull()
            ->and($active->assurance)->toBe('self')
            ->and(RfidCard::where('hint', '!=', '63F2')->sole()->revoked_reason)->toBe('replaced');
    });
});

describe('signing with a card', function () {

    beforeEach(function () {
        config(['signature.devices.rfid.require_for_signing' => true]);
    });

    it('asks for the bound card, records it, and shows it on the signature', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        cardBind($this, $agent, $user)->assertOk();
        $primary = makePrimarySignature($user->id);

        $approval = cardApproval($user, $primary);
        $job = cardClaim($this, $agent, $approval->link);

        expect($job['purpose'])->toBe('sign_receipt')
            ->and($job['payload_hash'])->toBe(hash('sha256', minimalPdf()))
            ->and($job['rfid'])->toBe(['required' => true, 'salt' => cardVectorSalt(), 'hint' => '63F2', 'transports' => ['pcsc'], 'label' => 'UPLB ID']);

        cardComplete($this, $agent, $job, cardDigest(CARD_UID))->assertOk()->assertJson(['status' => 'completed']);

        app()->forgetScopedInstances();
        $signed = app(SignatureManager::class)->storeForDocument($primary, $user->id, cardDocument());
        $signed->update(['status' => 'signed', 'signed_at' => now()]);

        $audit = SignatureAudit::where('event', SignatureAudit::AGENT_APPROVED)->latest('id')->first();

        expect($signed->fresh()->cardSummary())->toBe('UPLB ID card 63F2 (self-enrolled)')
            ->and($audit->context)->toMatchArray(['card_hint' => '63F2', 'card_transport' => 'pcsc', 'card_assurance' => 'self'])
            ->and(implode("\n", $primary->documentUseSummaries()))->toContain('UPLB ID card 63F2 (self-enrolled)');

        $this->getJson(route('signature.verify', $signed->uuid))->assertOk()->assertJsonPath('card', 'UPLB ID card 63F2 (self-enrolled)');
    });

    it('refuses another card with the agreed message, and keeps the job open for the right one', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        cardBind($this, $agent, $user)->assertOk();
        $job = cardClaim($this, $agent, cardApproval($user, makePrimarySignature($user->id))->link);

        cardComplete($this, $agent, $job, cardDigest(OTHER_UID))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'card_mismatch')
            ->assertJsonPath('error.message', 'This is not the UPLB ID bound to your signature.');

        expect(AgentJob::where('uuid', $job['uuid'])->value('status'))->toBe('claimed');

        cardComplete($this, $agent, $job, cardDigest(CARD_UID))->assertOk();
    });

    it('requires a card on a job that needs one', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        cardBind($this, $agent, $user)->assertOk();
        $job = cardClaim($this, $agent, cardApproval($user, makePrimarySignature($user->id))->link);

        cardComplete($this, $agent, $job, null)->assertStatus(422)->assertJsonPath('error.code', 'card_required');
    });

    it('refuses a keyboard-type reader unless allowed', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        cardBind($this, $agent, $user)->assertOk();
        $job = cardClaim($this, $agent, cardApproval($user, makePrimarySignature($user->id))->link);

        cardComplete($this, $agent, $job, cardDigest(CARD_UID), ['transport' => 'hid_wedge'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'card_transport_refused');

        config(['signature.devices.rfid.allow_hid_wedge' => true]);

        expect(app(AgentJobService::class)->payload(AgentJob::where('uuid', $job['uuid'])->first())['rfid']['transports'])
            ->toBe(['pcsc', 'hid_wedge']);

        cardComplete($this, $agent, $job, cardDigest(CARD_UID), ['transport' => 'hid_wedge'])->assertOk();
        expect(AgentJob::where('uuid', $job['uuid'])->first()->meta['card']['transport'])->toBe('hid_wedge');
    });

    it('validates the card fields', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        cardBind($this, $agent, $user)->assertOk();
        $job = cardClaim($this, $agent, cardApproval($user, makePrimarySignature($user->id))->link);

        cardComplete($this, $agent, $job, strtoupper(cardDigest(CARD_UID)))->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');
        cardComplete($this, $agent, $job, cardDigest(CARD_UID), ['transport' => 'nfc'])->assertStatus(422)->assertJsonPath('error.code', 'invalid_request');

        // A card type this server doesn't know is kept as unknown.
        cardComplete($this, $agent, $job, cardDigest(CARD_UID), ['card_type' => 'desfire_ev3'])->assertOk();
        expect(AgentJob::where('uuid', $job['uuid'])->first()->meta['card']['card_type'])->toBe('unknown');
    });

    it('tells a signer without a card to bind it before any job is sent', function () {
        $user = cardUser();
        cardPair($this, $user);

        expect(fn () => cardApproval($user, makePrimarySignature($user->id)))
            ->toThrow(CardNotBoundException::class, 'Bind your UPLB ID first');

        expect(AgentJob::where('purpose', 'sign_receipt')->count())->toBe(0);
    });

    it('stops counting a revoked card, before and after the job is created', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        cardBind($this, $agent, $user)->assertOk();
        $primary = makePrimarySignature($user->id);

        $approval = cardApproval($user, $primary);
        $job = cardClaim($this, $agent, $approval->link);

        app(AgentCardService::class)->revoke(RfidCard::sole(), 'lost');

        cardComplete($this, $agent, $job, cardDigest(CARD_UID))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'card_not_bound');

        expect($approval->job->fresh()->status)->toBe('rejected')
            ->and($approval->job->fresh()->reason)->toBe('card_not_bound')
            ->and(fn () => cardApproval($user, $primary))->toThrow(CardNotBoundException::class);
    });
});

describe('jobs without a card', function () {

    it('sends and verifies a signing job exactly as before when cards are not required', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        $approval = cardApproval($user, makePrimarySignature($user->id));
        $job = cardClaim($this, $agent, $approval->link);

        expect(array_keys($job))->toBe(['uuid', 'purpose', 'status', 'nonce', 'user_id', 'payload_hash', 'document', 'signer', 'expires_at'])
            ->and($approval->job->fresh()->rfid_required)->toBeFalse();

        // A card sent anyway changes nothing: the proof is over the plain payload hash.
        cardCall($this, $agent, "/signature/agent/jobs/{$job['uuid']}/complete", [
            'proof' => cardSign($agent['identity'], DeviceProofVerifier::message('sign_receipt', $job['nonce'], $job['user_id'], $job['payload_hash'])),
            'card'  => ['digest' => cardDigest(CARD_UID), 'transport' => 'pcsc', 'card_type' => 'unknown'],
        ])->assertOk()->assertExactJson(['status' => 'completed']);

        expect($approval->job->fresh()->meta)->toBeNull()
            ->and(SignatureAudit::where('event', SignatureAudit::AGENT_APPROVED)->sole()->context)->not->toHaveKey('card_hint');
    });

    it('never asks for a card, nor reads the table, when cards are off', function () {
        config(['signature.devices.rfid.enabled' => false, 'signature.devices.rfid.require_for_signing' => true]);
        Schema::drop('digital_signature_rfid_cards');

        $user = cardUser();
        $agent = cardPair($this, $user);
        $job = cardClaim($this, $agent, cardApproval($user, makePrimarySignature($user->id))->link);

        expect($job)->not->toHaveKey('rfid');
        cardComplete($this, $agent, $job, null)->assertOk();

        Livewire::test(SigningDevices::class)->assertDontSee('UPLB ID card');
    });

    it('accepts the agent\'s card reject reasons', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);
        [$created] = app(AgentCardService::class)->createBindJob($user->id);

        cardCall($this, $agent, "/signature/agent/jobs/{$created->uuid}/reject", ['reason' => 'card_timeout'])->assertOk();

        expect($created->fresh()->reason)->toBe('card_timeout');
    });
});

describe('card label', function () {

    it('sends the configured label, trimmed to 40 characters, and uses it in messages', function () {
        config(['signature.devices.rfid.card_label' => '  '.str_repeat('Campus card ', 5).'  ']);
        $user = cardUser();
        $agent = cardPair($this, $user);
        [, $link] = app(AgentCardService::class)->createBindJob($user->id);

        $job = cardClaim($this, $agent, $link);

        expect($job['rfid']['label'])->toBe(mb_substr(str_repeat('Campus card ', 5), 0, 40))
            ->and(mb_strlen($job['rfid']['label']))->toBe(40);

        config(['signature.devices.rfid.card_label' => 'Faculty ID']);
        expect(fn () => app(AgentCardService::class)->assertCanRequire($user->id, 'sign_receipt'))
            ->toThrow(CardNotBoundException::class, 'Bind your Faculty ID first');
    });
});

describe('managing cards', function () {

    it('binds, replaces and revokes from the signing devices component', function () {
        $user = cardUser();
        $agent = cardPair($this, $user);

        $component = Livewire::test(SigningDevices::class)
            ->assertSee('UPLB ID card')
            ->assertSee('Bind UPLB ID')
            ->call('startCardBinding')
            ->assertDispatched('kukux-signature:agent-approval')
            ->assertSee('Tap your UPLB ID on the card reader');

        $job = cardClaim($this, $agent, $component->get('bindLink'));
        cardComplete($this, $agent, $job, cardDigest(CARD_UID))->assertOk();

        $component->call('refreshCardBinding')
            ->assertSee('Bound your UPLB ID, card 63F2.')
            ->assertSee('Self-enrolled')
            ->assertSee('Replace')
            ->call('revokeCard')
            ->assertSee('UPLB ID card 63F2 no longer counts for your signature.')
            ->assertSee('Bind UPLB ID');

        expect(RfidCard::sole()->revoked_reason)->toBe('lost');
    });

    it('says why a binding failed', function () {
        $other = cardUser(43, 'Maria Santos');
        cardBind($this, cardPair($this, $other), $other)->assertOk();

        $user = cardUser(42);
        $agent = cardPair($this, $user);

        $component = Livewire::test(SigningDevices::class)->call('startCardBinding');
        cardComplete($this, $agent, cardClaim($this, $agent, $component->get('bindLink')), cardDigest(CARD_UID))->assertStatus(409);

        $component->call('refreshCardBinding')->assertSee('already bound to another account');
    });

    it('needs a paired computer to bind', function () {
        cardUser();

        Livewire::test(SigningDevices::class)
            ->call('startCardBinding')
            ->assertSee('Pair Kukux Sign Agent first')
            ->assertNotDispatched('kukux-signature:agent-approval');
    });

    it('lets an officer verify a card in person, but not their own', function () {
        $user = cardUser();
        cardBind($this, cardPair($this, $user), $user)->assertOk();
        $card = RfidCard::sole();
        $cards = app(AgentCardService::class);

        expect(fn () => $cards->verifyInPerson($card, $user->id))->toThrow(InvalidArgumentException::class);

        cardUser(7, 'Records Officer');
        $cards->verifyInPerson($card, 7);

        expect($card->fresh()->assurance)->toBe('in_person')
            ->and($card->fresh()->verified_by)->toBe(7)
            ->and($card->fresh()->summary())->toBe('UPLB ID card 63F2 (verified in person)')
            ->and(SignatureAudit::where('event', SignatureAudit::RFID_VERIFIED)->sole()->actor_user_id)->toBe(7);
    });
});
