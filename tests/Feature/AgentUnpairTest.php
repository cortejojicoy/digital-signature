<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Kukux\DigitalSignature\Agent\AgentJobService;
use Kukux\DigitalSignature\Agent\AgentPairingService;
use Kukux\DigitalSignature\Events\AgentJobUpdated;
use Kukux\DigitalSignature\Filament\Livewire\SigningDevices;
use Kukux\DigitalSignature\Hub\Identity\AuditPresenter;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\AgentPairing;
use Kukux\DigitalSignature\Models\AgentToken;
use Kukux\DigitalSignature\Models\RfidCard;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Models\SigningDevice;
use Kukux\DigitalSignature\Security\DeviceProofVerifier;
use Kukux\DigitalSignature\Tests\Support\TestUser;
use Livewire\Livewire;

/*
 * Unpairing a computer (agent-window-and-unpair-sync-plan.md §B): one audit
 * row per unpair, and the work still waiting on the computer closes with it
 * (Listeners\CloseDeviceWork), whoever unpaired it.
 */

const UNPAIR_AGENT_VERSION = '1.0.0';

function unpairKey(): array
{
    $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $spki = preg_replace('/-----[A-Z ]+-----|\s+/', '', openssl_pkey_get_details($private)['key']);

    return ['private' => $private, 'spki' => $spki];
}

function unpairSign(array $key, string $message): string
{
    openssl_sign($message, $der, $key['private'], OPENSSL_ALGO_SHA256);

    return base64_encode($der);
}

function unpairPost($test, string $path, array $body): TestResponse
{
    return $test->call('POST', $path, [], [], [], [
        'CONTENT_TYPE'         => 'application/json',
        'HTTP_ACCEPT'          => 'application/json',
        'HTTP_X_AGENT_VERSION' => UNPAIR_AGENT_VERSION,
    ], json_encode($body));
}

/** The agent's Unpair: an authenticated DELETE /signature/agent/device with no body. */
function unpairFromAgent($test, array $agent): TestResponse
{
    $path = '/signature/agent/device';
    $timestamp = (string) now()->getTimestamp();
    $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    $payload = hash('sha256', "DELETE|{$path}||{$timestamp}");

    return $test->call('DELETE', $path, [], [], [], [
        'HTTP_ACCEPT'            => 'application/json',
        'HTTP_X_AGENT_VERSION'   => UNPAIR_AGENT_VERSION,
        'HTTP_AUTHORIZATION'     => 'Bearer '.$agent['token'],
        'HTTP_X_AGENT_TIMESTAMP' => $timestamp,
        'HTTP_X_AGENT_NONCE'     => $nonce,
        'HTTP_X_AGENT_PROOF'     => unpairSign($agent['session'], DeviceProofVerifier::message('request', $nonce, $agent['user_id'], $payload)),
    ]);
}

function unpairUser(int $id = 42): TestUser
{
    $user = TestUser::create(['id' => $id, 'name' => 'Juan dela Cruz', 'email' => "unpair{$id}@example.test"]);
    Auth::login($user);

    return $user;
}

/** Pair a computer for $user: web start, agent lookup and claim, web confirm, agent poll. */
function unpairPair($test, TestUser $user): array
{
    [$identity, $session] = [unpairKey(), unpairKey()];
    $code = app(AgentPairingService::class)->start($user->id)['user_code'];
    $lookup = unpairPost($test, '/signature/agent/pairings/lookup', ['user_code' => $code])->assertOk()->json();
    $bound = hash('sha256', base64_decode($identity['spki']).base64_decode($session['spki']));

    $claim = unpairPost($test, "/signature/agent/pairings/{$lookup['pairing']}/claim", [
        'user_code' => $code, 'algorithm' => 'ES256',
        'identity_public_key' => $identity['spki'], 'session_public_key' => $session['spki'],
        'protection' => 'secure_enclave', 'user_presence' => true, 'attestation' => null,
        'device' => [
            'platform' => 'macos', 'os_version' => '15.1.0', 'model' => 'MacBook Pro', 'form_factor' => 'laptop',
            'label' => 'Work Mac', 'hardware_id_hash' => hash('sha256', "hw-{$user->id}"),
        ],
        'agent_version' => UNPAIR_AGENT_VERSION,
        'proof' => unpairSign($identity, DeviceProofVerifier::message('register_agent', $lookup['nonce'], $lookup['user_id'], $bound)),
    ])->assertOk()->json();

    $device = app(AgentPairingService::class)->confirm(AgentPairing::where('uuid', $lookup['pairing'])->firstOrFail(), $user->id);
    $poll = unpairPost($test, "/signature/agent/pairings/{$lookup['pairing']}/poll", ['poll_secret' => $claim['poll_secret']])->assertOk()->json();

    return ['identity' => $identity, 'session' => $session, 'token' => $poll['token'], 'user_id' => $lookup['user_id'], 'device' => $device];
}

/** A signing job waiting for the computer; claimed by it when asked. */
function unpairJob(int $userId, ?SigningDevice $claimedBy = null): AgentJob
{
    [$job, $link] = app(AgentJobService::class)->create($userId, 'sign_receipt', 'Accomplishment Report', hash('sha256', Str::random()));

    if ($claimedBy !== null) {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        app(AgentJobService::class)->claim($claimedBy, $job->uuid, $query['t']);
    }

    return $job->fresh();
}

/** A re-pairing of $device the owner hasn't confirmed yet. */
function unpairOpenRepair(SigningDevice $device): AgentPairing
{
    return AgentPairing::create([
        'uuid'               => (string) Str::uuid(),
        'user_id'            => $device->user_id,
        'user_code_hash'     => hash('sha256', 'code'),
        'nonce'              => Str::random(43),
        'status'             => 'awaiting_confirmation',
        'replaces_device_id' => $device->id,
        'expires_at'         => now()->addMinutes(10),
    ]);
}

function unpairCard(SigningDevice $device): RfidCard
{
    return RfidCard::create([
        'user_id'     => $device->user_id,
        'digest_hmac' => hash('sha256', 'card'),
        'hint'        => '63F2',
        'card_type'   => 'mifare_classic',
        'transport'   => 'pcsc',
        'device_id'   => $device->id,
        'assurance'   => RfidCard::ASSURANCE_SELF,
        'bound_at'    => now(),
    ]);
}

function unpairAudits(string $event): \Illuminate\Support\Collection
{
    return SignatureAudit::query()->where('event', $event)->get();
}

beforeEach(function () {
    config(['signature.devices.agent.enabled' => true]);
    Storage::fake('testing');
    Notification::fake();
});

describe('unpairing from the agent', function () {

    it('revokes the device and its tokens, and records one agent.unpaired from the computer', function () {
        $agent = unpairPair($this, unpairUser());

        unpairFromAgent($this, $agent)->assertNoContent();

        $device = $agent['device']->fresh();
        $audits = unpairAudits(SignatureAudit::AGENT_UNPAIRED);

        expect($device->status)->toBe('revoked')
            ->and($device->revoked_at)->not->toBeNull()
            ->and(AgentToken::where('device_id', $device->id)->whereNull('revoked_at')->exists())->toBeFalse()
            ->and($audits)->toHaveCount(1)
            ->and($audits->first()->device_id)->toBe($device->id)
            ->and($audits->first()->subject_user_id)->toBe(42)
            ->and($audits->first()->actor_user_id)->toBe(42)
            ->and($audits->first()->context)->toMatchArray(['source' => 'agent', 'label' => 'Work Mac'])
            ->and(unpairAudits(SignatureAudit::AGENT_RELEASED))->toBeEmpty();
    });

    it("rejects the user's pending and claimed jobs with device_unpaired, and tells the waiting page", function () {
        Event::fake([AgentJobUpdated::class]);

        $user = unpairUser();
        $agent = unpairPair($this, $user);
        $pending = unpairJob($user->id);
        $claimed = unpairJob($user->id, $agent['device']);
        $completed = tap(unpairJob($user->id))->update(['status' => 'completed', 'completed_at' => now()]);

        $other = TestUser::create(['id' => 43, 'name' => 'Maria', 'email' => 'maria@example.test']);
        $othersJob = unpairJob($other->id);

        unpairFromAgent($this, $agent)->assertNoContent();

        expect($pending->fresh())->status->toBe('rejected')->reason->toBe('device_unpaired')
            ->and($claimed->fresh())->status->toBe('rejected')->reason->toBe('device_unpaired')
            ->and($completed->fresh()->status)->toBe('completed')
            ->and($othersJob->fresh()->status)->toBe('pending');

        Event::assertDispatched(AgentJobUpdated::class, fn ($e) => $e->job->is($pending) && $e->job->reason === 'device_unpaired');
        Event::assertDispatched(AgentJobUpdated::class, fn ($e) => $e->job->is($claimed) && $e->job->reason === 'device_unpaired');
        Event::assertNotDispatched(AgentJobUpdated::class, fn ($e) => $e->job->is($completed) || $e->job->is($othersJob));

        $this->getJson(route('signature.agent.web.job', $claimed->uuid))
            ->assertOk()
            ->assertJsonPath('status', 'rejected')
            ->assertJsonPath('reason', 'device_unpaired');
    });

    it('leaves a hub transfer job to expire, so an admin can still approve the transfer', function () {
        $user = unpairUser();
        $agent = unpairPair($this, $user);
        [$transfer] = app(AgentJobService::class)->create($user->id, 'transfer', 'Move your signature', hash('sha256', 'transfer'));

        unpairFromAgent($this, $agent)->assertNoContent();

        expect($transfer->fresh()->status)->toBe('pending');
    });

    it('rejects an open pairing that would re-pair the computer', function () {
        $agent = unpairPair($this, unpairUser());
        $repair = unpairOpenRepair($agent['device']);

        unpairFromAgent($this, $agent)->assertNoContent();

        expect($repair->fresh()->status)->toBe('rejected');
    });

    it('keeps the bound ID card bound', function () {
        $agent = unpairPair($this, unpairUser());
        $card = unpairCard($agent['device']);

        unpairFromAgent($this, $agent)->assertNoContent();

        expect($card->fresh())
            ->isActive()->toBeTrue()
            ->revoked_reason->toBeNull()
            ->device_id->toBe($agent['device']->id);
    });

    it('answers a second unpair with 401 and records nothing more', function () {
        $agent = unpairPair($this, unpairUser());

        unpairFromAgent($this, $agent)->assertNoContent();
        unpairFromAgent($this, $agent)->assertUnauthorized();

        expect(unpairAudits(SignatureAudit::AGENT_UNPAIRED))->toHaveCount(1);
    });

    it('accepts device_unpaired as an agent reject reason', function () {
        expect(AgentJobService::REJECT_REASONS)->toContain('device_unpaired');
    });
});

describe('unpairing elsewhere', function () {

    it('records agent.unpaired from the web when the owner revokes the computer', function () {
        $user = unpairUser();
        $agent = unpairPair($this, $user);
        $job = unpairJob($user->id);

        Livewire::test(SigningDevices::class)
            ->call('revoke', $agent['device']->uuid)
            ->assertSee('can no longer sign as you')
            ->assertDontSee('was unpaired');

        $audits = unpairAudits(SignatureAudit::AGENT_UNPAIRED);

        expect($agent['device']->fresh()->status)->toBe('revoked')
            ->and($audits)->toHaveCount(1)
            ->and($audits->first()->context['source'])->toBe('web')
            ->and($job->fresh()->reason)->toBe('device_unpaired');
    });

    it('records nothing for a browser device revoked on the web', function () {
        $user = unpairUser();
        $browser = SigningDevice::create([
            'uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'label' => 'Chrome on Mac',
            'public_key' => 'test', 'key_fingerprint' => bin2hex(random_bytes(32)), 'algorithm' => 'ES256',
            'kind' => 'browser', 'protection' => 'browser', 'device_type' => 'desktop', 'status' => 'active',
        ]);
        $job = unpairJob($user->id);

        Livewire::test(SigningDevices::class)->call('revoke', $browser->uuid);

        expect($browser->fresh()->status)->toBe('revoked')
            ->and(unpairAudits(SignatureAudit::AGENT_UNPAIRED))->toBeEmpty()
            ->and($job->fresh()->status)->toBe('pending');
    });

    it('still records only agent.released for an admin release, and closes the jobs too', function () {
        $user = unpairUser();
        $agent = unpairPair($this, $user);
        $job = unpairJob($user->id, $agent['device']);

        $admin = TestUser::create(['id' => 1, 'name' => 'Admin', 'email' => 'admin@example.test']);

        app(AgentPairingService::class)->release($agent['device']->fresh(), actorId: $admin->id);

        expect(unpairAudits(SignatureAudit::AGENT_RELEASED))->toHaveCount(1)
            ->and(unpairAudits(SignatureAudit::AGENT_UNPAIRED))->toBeEmpty()
            ->and($job->fresh()->reason)->toBe('device_unpaired');
    });

    it('shows the unpair in the hub history as from the computer', function () {
        $agent = unpairPair($this, unpairUser());
        unpairFromAgent($this, $agent)->assertNoContent();

        $row = AuditPresenter::row(unpairAudits(SignatureAudit::AGENT_UNPAIRED)->first());

        expect($row['what'])->toBe('Computer unpaired')
            ->and($row['how'])->toContain('from the computer')
            ->and($row['outcome'])->toBe('Revoked')
            ->and(AuditPresenter::events())->toHaveKey(SignatureAudit::AGENT_UNPAIRED);
    });
});

describe('signing devices component', function () {

    it('polls every 15 s while the account has an active computer', function () {
        $agent = unpairPair($this, unpairUser());

        Livewire::test(SigningDevices::class)->assertSeeHtml('wire:poll.15s.visible');

        app(AgentPairingService::class)->unpairFromWeb($agent['device']->fresh());

        Livewire::test(SigningDevices::class)
            ->assertDontSeeHtml('wire:poll.15s.visible')
            ->assertDontSeeHtml('wire:poll.2s="refreshPairing"');
    });

    it('does not poll without a computer, and keeps the 2 s poll while pairing', function () {
        unpairUser();

        Livewire::test(SigningDevices::class)
            ->assertDontSeeHtml('wire:poll')
            ->call('startPairing')
            ->assertSeeHtml('wire:poll.2s="refreshPairing"')
            ->assertDontSeeHtml('wire:poll.15s.visible');
    });

    it('says so when a computer active at mount is unpaired from the agent', function () {
        $agent = unpairPair($this, unpairUser());

        $component = Livewire::test(SigningDevices::class)->assertDontSee('was unpaired');

        unpairFromAgent($this, $agent)->assertNoContent();

        $component->call('$refresh')
            ->assertSee('Work Mac was unpaired.')
            ->assertSee('Pair desktop agent')
            ->assertDontSeeHtml('wire:poll.15s.visible');
    });

    it('refreshes on the signature-devices-changed event', function () {
        $agent = unpairPair($this, unpairUser());

        $component = Livewire::test(SigningDevices::class);

        app(AgentPairingService::class)->release($agent['device']->fresh());

        $component->dispatch('signature-devices-changed')->assertSee('Work Mac was unpaired.');
    });
});
