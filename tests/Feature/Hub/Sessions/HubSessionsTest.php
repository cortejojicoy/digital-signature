<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Kukux\DigitalSignature\Agent\AgentPairingService;
use Kukux\DigitalSignature\Contracts\HubEventPublisher;
use Kukux\DigitalSignature\Hub\Identity\IdentityService;
use Kukux\DigitalSignature\Hub\OAuth\HubAppRegistrar;
use Kukux\DigitalSignature\Hub\OAuth\HubOAuthServer;
use Kukux\DigitalSignature\Hub\Sessions\HubSessions;
use Kukux\DigitalSignature\Hub\Sessions\WebSessionHandoff;
use Kukux\DigitalSignature\Models\HubCode;
use Kukux\DigitalSignature\Models\HubHandoff;
use Kukux\DigitalSignature\Models\HubOutboxMessage;
use Kukux\DigitalSignature\Models\HubSession;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Security\DeviceProofVerifier;
use Kukux\DigitalSignature\Tests\Feature\Hub\HubIdentityTestCase;

/*
 * Device-bound sessions (docs/hub/sessions.md): every hub web session is
 * tied to the computer it came from; unpairing it, "Sign out everywhere",
 * a release, separation or a transfer ends them; each start and end is a
 * session event for the other apps.
 */

uses(HubIdentityTestCase::class);

const HUB_SAFARI_ON_MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

beforeEach(function () {
    $this->skipBelowFilament4();

    config(['signature.hub.events.driver' => 'kafka', 'signature.hub.events.webhooks' => false]);

    $this->hubPanels();

    // Any `web` route: EnsureHubSessionActive is on the group in hub mode.
    Route::middleware('web')->get('/_hub-test/me', fn () => response()->json(['user' => auth()->id()]));
    Route::middleware('web')->post('/_hub-test/logout', function () {
        auth()->logout();

        return response()->json(['ok' => true]);
    });

    $this->juan = $this->hubUser(42, 'Juan Dela Cruz');
    $this->identified($this->juan, $this->person('Juan Dela Cruz', '2004-0001'));
    $this->agent = $this->pairComputer($this->juan);
});

/** The browser signs in with "Sign in with your computer" (as AgentLoginTest drives it). */
function signInWithComputer($test, string $browser = 'a'): void
{
    $challenge = $test->fromBrowser($browser, 'POST', '/signature/hub/login/challenges', [], ['HTTP_USER_AGENT' => HUB_SAFARI_ON_MAC])->assertCreated()->json();
    parse_str(parse_url($challenge['link'], PHP_URL_QUERY), $query);

    $job = $test->agentRequest($test->agent, 'POST', "/signature/agent/logins/{$challenge['uuid']}/claim", ['link_token' => $query['t']])->assertOk()->json();

    $test->agentRequest($test->agent, 'POST', "/signature/agent/jobs/{$job['uuid']}/complete", [
        'proof' => $test->agentSignature($test->agent['identity'], DeviceProofVerifier::message('login', $job['nonce'], $job['user_id'], $job['payload_hash'])),
    ])->assertOk();

    $test->fromBrowser($browser, 'GET', "/signature/hub/login/challenges/{$challenge['uuid']}", [], ['HTTP_USER_AGENT' => HUB_SAFARI_ON_MAC])
        ->assertJsonPath('status', 'approved');
}

/** "Open in browser" in the agent: the web_session job, approved; returns the completion response. */
function openFromAgent($test): array
{
    $job = $test->agentRequest($test->agent, 'POST', '/signature/agent/web-sessions')
        ->assertOk()
        ->assertJsonPath('purpose', 'web_session')
        ->assertJsonPath('status', 'claimed')
        ->assertJsonPath('document.title', 'Open UPLB Signature in your browser')
        ->json();

    return $test->agentRequest($test->agent, 'POST', "/signature/agent/jobs/{$job['uuid']}/complete", [
        'proof' => $test->agentSignature($test->agent['identity'], DeviceProofVerifier::message('web_session', $job['nonce'], $job['user_id'], $job['payload_hash'])),
    ])->assertOk()->json();
}

/** The outbox after pairComputer's own device.paired. */
function outboxTypes(): array
{
    return HubOutboxMessage::query()->orderBy('id')->pluck('type')->reject(fn ($t) => $t === 'device.paired')->values()->all();
}

describe('signing in', function () {

    it('ties the session from "Sign in with your computer" to that computer', function () {
        signInWithComputer($this);

        $session = HubSession::sole();

        expect($session->user_id)->toBe(42)
            ->and($session->device_id)->toBe($this->agent['device']->id)
            ->and($session->created_via)->toBe(HubSession::VIA_AGENT_LOGIN)
            ->and($session->browser)->toBe('Safari on macOS')
            ->and($session->personnel_key)->toBe('p-juan-dela-cruz')
            ->and($session->sid)->toMatch('/^hs_[0-9A-Z]{26}$/')
            ->and($session->getRawOriginal('session_id'))->not->toBe($this->browserSessions['a']);

        $started = HubOutboxMessage::query()->where('type', 'session.started')->sole();
        expect($started->topic)->toBe('SIGNATURE_HUB.LIVE.session')
            ->and($started->message_key)->toBe('p-juan-dela-cruz')
            ->and($started->payload)->toMatchArray([
                'type' => 'session.started', 'version' => 1, 'sub' => 'p-juan-dela-cruz', 'sid' => $session->sid,
                'device_uuid' => $this->agent['device']->uuid, 'via' => 'agent_login', 'app' => 'hub',
            ])
            ->and($started->payload)->not->toHaveKeys(['ip', 'browser', 'session_id']);

        $this->fromBrowser('a', 'GET', '/_hub-test/me')->assertJsonPath('user', 42);
    });

    it('ties the session from "Pair this computer" to the new computer', function () {
        // The test computer is Juan's from beforeEach: free it for the guest.
        $this->agentRequest($this->agent, 'DELETE', '/signature/agent/device')->assertNoContent();

        $started = $this->fromBrowser('c', 'POST', '/signature/hub/pairings')->json();
        $agent = $this->agentClaims($started['user_code']);
        $this->fromBrowser('c', 'POST', "/signature/hub/pairings/{$started['pairing']}/confirm", ['device_type' => 'laptop'])->assertOk();

        $session = HubSession::sole();
        expect($session->created_via)->toBe(HubSession::VIA_PAIRING)
            ->and($session->user_id)->toBe((int) $agent['user_id'])
            ->and($session->device_id)->not->toBeNull()
            ->and($session->personnel_key)->toBeNull();
    });

    it('opens the hub from the agent with a single-use link', function () {
        $done = openFromAgent($this);

        expect($done['status'])->toBe('completed')
            ->and($done['handoff_url'])->toStartWith('http://localhost/signature/hub/handoff/')
            ->and(HubHandoff::sole()->code_hash)->toBe(hash('sha256', basename($done['handoff_url'])));

        $response = $this->fromBrowser('a', 'GET', parse_url($done['handoff_url'], PHP_URL_PATH), [], ['HTTP_USER_AGENT' => HUB_SAFARI_ON_MAC]);

        $response->assertStatus(303);
        expect($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->get('Location'))->not->toContain('handoff')
            ->and($this->browserUserId('a'))->toBe(42);

        expect(HubSession::sole())->created_via->toBe(HubSession::VIA_AGENT_OPEN)
            ->and(SignatureAudit::where('event', SignatureAudit::LOGIN_AGENT_OPEN)->sole()->context)
            ->toMatchArray(['purpose' => 'web_session', 'browser' => 'Safari on macOS', 'agent_ip' => '127.0.0.1']);

        // Spent: another browser gets nothing from it.
        $this->fromBrowser('b', 'GET', parse_url($done['handoff_url'], PHP_URL_PATH))->assertForbidden();
        expect($this->browserUserId('b'))->toBeNull();
    });

    it('refuses an expired link, and one opened from another network', function () {
        $done = openFromAgent($this);
        $this->travel(61)->seconds();
        $this->fromBrowser('a', 'GET', parse_url($done['handoff_url'], PHP_URL_PATH))->assertForbidden();

        $this->travelBack();
        $done = openFromAgent($this);
        $this->fromBrowser('b', 'GET', parse_url($done['handoff_url'], PHP_URL_PATH), [], ['REMOTE_ADDR' => '10.9.9.9'])->assertForbidden();

        expect($this->browserUserId('b'))->toBeNull()
            ->and(HubSession::count())->toBe(0)
            ->and(SignatureAudit::where('event', SignatureAudit::LOGIN_AGENT_OPEN)->latest('id')->first()->context)
            ->toMatchArray(['network_differs' => true, 'refused' => 'network_differs']);
    });

    it('allows another network when handoff_same_network is off, and audits it', function () {
        config(['signature.hub.sessions.handoff_same_network' => false]);
        $done = openFromAgent($this);

        $this->fromBrowser('a', 'GET', parse_url($done['handoff_url'], PHP_URL_PATH), [], ['REMOTE_ADDR' => '10.9.9.9'])->assertStatus(303);

        expect($this->browserUserId('a'))->toBe(42)
            ->and(SignatureAudit::where('event', SignatureAudit::LOGIN_AGENT_OPEN)->sole()->context)
            ->toHaveKey('network_differs', true)->not->toHaveKey('refused');
    });

    it('needs a proof by the identity key for the link', function () {
        $job = $this->agentRequest($this->agent, 'POST', '/signature/agent/web-sessions')->json();

        $this->agentRequest($this->agent, 'POST', "/signature/agent/jobs/{$job['uuid']}/complete", [
            'proof' => $this->agentSignature($this->agent['session'], DeviceProofVerifier::message('web_session', $job['nonce'], $job['user_id'], $job['payload_hash'])),
        ])->assertStatus(422)->assertJsonPath('error.code', 'invalid_proof');

        expect(HubHandoff::count())->toBe(0);
    });

    it('tells the agent this server has web sessions', function () {
        $this->agentRequest($this->agent, 'GET', '/signature/agent/status')->assertOk()->assertJsonPath('features.web_sessions', true);
    });
});

describe('ending', function () {

    it('lists the browsers this computer signed in, and signs them all out', function () {
        signInWithComputer($this, 'a');
        signInWithComputer($this, 'b');

        $list = $this->agentRequest($this->agent, 'GET', '/signature/agent/sessions')->assertOk()->json();
        expect($list['sessions'])->toHaveCount(2)
            ->and($list['sessions'][0])->toHaveKeys(['sid', 'browser', 'ip', 'created_via', 'last_seen_at', 'expires_at'])
            ->and($list['live_updates'])->toBeNull();

        $this->agentRequest($this->agent, 'DELETE', '/signature/agent/sessions')->assertOk()->assertJsonPath('ended', 2);

        // Gone from the session store at once: no request needed.
        expect($this->browserUserId('a'))->toBeNull()
            ->and($this->browserUserId('b'))->toBeNull()
            ->and(HubSession::whereNull('ended_at')->count())->toBe(0)
            ->and(HubSession::pluck('end_reason')->unique()->all())->toBe([HubSession::SIGN_OUT_EVERYWHERE])
            ->and(outboxTypes())->toBe(['session.started', 'session.started', 'session.revoked', 'session.revoked'])
            ->and(SignatureAudit::where('event', SignatureAudit::HUB_SESSIONS_REVOKED)->sole()->context)
            ->toMatchArray(['reason' => 'sign_out_everywhere', 'count' => 2]);
    });

    it('signs out one browser', function () {
        signInWithComputer($this, 'a');
        signInWithComputer($this, 'b');
        $sid = HubSession::orderBy('id')->first()->sid;

        $this->agentRequest($this->agent, 'DELETE', "/signature/agent/sessions/{$sid}")->assertOk()->assertJsonPath('ended', 1);

        expect($this->browserUserId('a'))->toBeNull()->and($this->browserUserId('b'))->toBe(42);
    });

    it('never ends another computer\'s sessions', function () {
        signInWithComputer($this, 'a');
        $maria = $this->hubUser(43, 'Maria');
        $this->identified($maria, $this->person('Maria Santos', '2004-0002'));
        $other = $this->pairComputer($maria, ['hardware_id_hash' => str_repeat('cd', 32)]);

        $sid = HubSession::sole()->sid;
        $this->agentRequest($other, 'DELETE', "/signature/agent/sessions/{$sid}")->assertOk()->assertJsonPath('ended', 0);
        $this->agentRequest($other, 'GET', '/signature/agent/sessions')->assertJsonCount(0, 'sessions');

        expect($this->browserUserId('a'))->toBe(42);
    });

    it('signs every browser out when the computer is unpaired from the agent', function () {
        signInWithComputer($this, 'a');

        $this->agentRequest($this->agent, 'DELETE', '/signature/agent/device')->assertNoContent();

        expect($this->browserUserId('a'))->toBeNull()
            ->and(HubSession::sole()->end_reason)->toBe(HubSession::DEVICE_UNPAIRED)
            ->and(outboxTypes())->toBe(['session.started', 'session.revoked', 'device.unpaired']);

        $unpaired = HubOutboxMessage::where('type', 'device.unpaired')->sole();
        expect($unpaired->topic)->toBe('SIGNATURE_HUB.LIVE.device')
            ->and($unpaired->payload['device_uuid'])->toBe($this->agent['device']->uuid);
    });

    it('says `released` when an admin releases the computer', function () {
        signInWithComputer($this, 'a');

        $admin = $this->hubUser(7, 'Admin');
        app(AgentPairingService::class)->release($this->agent['device']->fresh(), $admin->id);

        expect(HubSession::sole()->end_reason)->toBe(HubSession::RELEASED)
            ->and(HubOutboxMessage::where('type', 'session.revoked')->sole()->payload['reason'])->toBe('released');
    });

    it('says `separated` when HR reports the person left', function () {
        signInWithComputer($this, 'a');

        app(IdentityService::class)->separate('p-juan-dela-cruz');

        expect(HubSession::sole()->end_reason)->toBe(HubSession::SEPARATED)
            ->and($this->browserUserId('a'))->toBeNull();
    });

    it('ends only this browser\'s session when it signs out (session.ended)', function () {
        signInWithComputer($this, 'a');
        signInWithComputer($this, 'b');

        $this->fromBrowser('a', 'POST', '/_hub-test/logout')->assertOk();

        $ended = HubOutboxMessage::where('type', 'session.ended')->sole();
        expect($ended->payload['reason'])->toBe('signed_out')
            ->and(HubSession::whereNull('ended_at')->count())->toBe(1)
            ->and($this->browserUserId('b'))->toBe(42)
            ->and($this->agent['device']->fresh()->isActive())->toBeTrue();
    });

    it('signs a browser out at its next request once its session is ended elsewhere', function () {
        signInWithComputer($this, 'a');
        $row = HubSession::sole();

        // Ended, but the Laravel session survived (say, a store that couldn't be reached).
        HubSession::whereKey($row->id)->update(['ended_at' => now(), 'end_reason' => 'device_unpaired']);
        cache()->forget('signature:hub-sid:'.$row->sid);
        cache()->forget('signature:hub-sid-seen:'.$row->sid);

        $this->fromBrowser('a', 'GET', '/_hub-test/me')->assertStatus(401)->assertJsonPath('error', 'session_ended');
        $this->fromBrowser('a', 'GET', '/_hub-test/me')->assertOk()->assertJsonPath('user', null);
    });

    it('expires a session idle longer than hub.sessions.idle', function () {
        config(['signature.hub.sessions.idle' => 600]);
        signInWithComputer($this, 'a');

        $this->travel(11)->minutes();

        $this->fromBrowser('a', 'GET', '/_hub-test/me')->assertStatus(401);
        expect(HubSession::sole()->end_reason)->toBe(HubSession::EXPIRED)
            ->and(HubOutboxMessage::where('type', 'session.ended')->sole()->payload['reason'])->toBe('expired');
    });

    it('expires a session at hub.sessions.absolute however active', function () {
        config(['signature.hub.sessions.absolute' => 3600]);
        signInWithComputer($this, 'a');

        foreach (range(1, 5) as $step) {
            $this->travel(15)->minutes();
            $this->fromBrowser('a', 'GET', '/_hub-test/me');
        }

        expect(HubSession::sole()->end_reason)->toBe(HubSession::EXPIRED)
            ->and($this->browserUserId('a'))->toBeNull();
    });
});

describe('apps', function () {

    it('tells an app which hub session and computer its sign-in came from', function () {
        $registered = app(HubAppRegistrar::class)->create('performance', 'Performance', ['https://performance.test/cb']);
        signInWithComputer($this, 'a');
        $sid = HubSession::sole()->sid;

        $verifier = str_repeat('v', 64);
        $authorize = $this->fromBrowser('a', 'GET', '/signature/hub/oauth/authorize?'.http_build_query([
            'response_type' => 'code', 'client_id' => 'performance', 'redirect_uri' => 'https://performance.test/cb',
            'code_challenge' => HubOAuthServer::challengeFor($verifier), 'code_challenge_method' => 'S256',
        ]));
        parse_str((string) parse_url((string) $authorize->headers->get('Location'), PHP_URL_QUERY), $query);

        expect(HubCode::sole()->sid)->toBe($sid);

        $this->postJson('/signature/hub/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => 'performance', 'client_secret' => $registered['client_secret'],
            'code' => $query['code'], 'redirect_uri' => 'https://performance.test/cb', 'code_verifier' => $verifier,
        ])->assertOk()
            ->assertJsonPath('sub', 'p-juan-dela-cruz')
            ->assertJsonPath('sid', $sid)
            ->assertJsonPath('device', $this->agent['device']->uuid);
    });

    it('sends session.revoked as a webhook to holder apps when webhooks are on', function () {
        config(['signature.hub.events.webhooks' => true]);
        $app = app(HubAppRegistrar::class)->create('amp', 'AMP', [], 'https://amp.test/signature/hub/webhook')['app'];
        \Kukux\DigitalSignature\Models\HubHolder::link($app->id, 'p-juan-dela-cruz');
        signInWithComputer($this, 'a');

        $this->agentRequest($this->agent, 'DELETE', '/signature/agent/sessions')->assertOk();

        $webhook = \Kukux\DigitalSignature\Models\HubWebhook::query()->where('event', 'session.revoked')->sole();
        expect($webhook->payload)->toMatchArray(['sub' => 'p-juan-dela-cruz', 'sid' => HubSession::sole()->sid, 'reason' => 'sign_out_everywhere']);
    });
});

describe('live updates', function () {

    beforeEach(function () {
        config([
            'broadcasting.default'                 => 'reverb',
            'broadcasting.connections.reverb'      => ['driver' => 'reverb', 'key' => 'app-key', 'secret' => 'app-secret', 'app_id' => '1', 'options' => ['host' => 'reverb.internal', 'port' => 8080, 'scheme' => 'http']],
            'signature.hub.sessions.live_updates' => ['host' => 'signature.uplb.edu.ph', 'port' => 443, 'scheme' => 'https'],
        ]);
    });

    it('tells the agent where to listen, with the public address', function () {
        $this->agentRequest($this->agent, 'GET', '/signature/agent/sessions')->assertOk()->assertJsonPath('live_updates', [
            'protocol' => 'pusher', 'key' => 'app-key', 'host' => 'signature.uplb.edu.ph', 'port' => 443, 'scheme' => 'https',
            'channel' => 'private-signature-agent.'.$this->agent['device']->uuid, 'event' => 'hub-sessions.changed',
        ]);
    });

    it('authorises the agent for its own channel only', function () {
        $channel = 'private-signature-agent.'.$this->agent['device']->uuid;

        $this->agentRequest($this->agent, 'POST', '/signature/agent/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => $channel])
            ->assertOk()->assertJsonPath('auth', 'app-key:'.hash_hmac('sha256', "123.456:{$channel}", 'app-secret'));

        $this->agentRequest($this->agent, 'POST', '/signature/agent/broadcasting/auth', ['socket_id' => '123.456', 'channel_name' => 'private-App.Models.User.42'])
            ->assertForbidden()->assertJsonPath('error.code', 'forbidden_channel');

        $this->agentRequest($this->agent, 'POST', '/signature/agent/broadcasting/auth', ['socket_id' => 'nope', 'channel_name' => $channel])
            ->assertStatus(422);
    });
});

describe('the relay', function () {

    beforeEach(function () {
        $this->published = new class implements HubEventPublisher
        {
            public array $sent = [];

            public int $failAfter = PHP_INT_MAX;

            public function publish(string $topic, string $key, array $message): void
            {
                if (count($this->sent) >= $this->failAfter) {
                    throw new RuntimeException('broker down');
                }

                $this->sent[] = [$topic, $key, $message['type']];
            }
        };

        app()->instance(HubEventPublisher::class, $this->published);
    });

    it('publishes the outbox in order, keyed by person', function () {
        signInWithComputer($this, 'a');
        $this->agentRequest($this->agent, 'DELETE', '/signature/agent/device');

        Artisan::call('signature:hub-relay', ['--once' => true]);

        expect($this->published->sent)->toBe([
            ['SIGNATURE_HUB.LIVE.device', 'p-juan-dela-cruz', 'device.paired'],
            ['SIGNATURE_HUB.LIVE.session', 'p-juan-dela-cruz', 'session.started'],
            ['SIGNATURE_HUB.LIVE.session', 'p-juan-dela-cruz', 'session.revoked'],
            ['SIGNATURE_HUB.LIVE.device', 'p-juan-dela-cruz', 'device.unpaired'],
        ])->and(HubOutboxMessage::whereNull('published_at')->count())->toBe(0);
    });

    it('stops at the first failure so nothing overtakes it, and retries it next time', function () {
        signInWithComputer($this, 'a');
        $this->agentRequest($this->agent, 'DELETE', '/signature/agent/sessions');
        $this->published->failAfter = 1;

        Artisan::call('signature:hub-relay', ['--once' => true]);

        $waiting = HubOutboxMessage::whereNull('published_at')->orderBy('id')->get();
        expect($this->published->sent)->toHaveCount(1)
            ->and($waiting->first()->attempts)->toBe(1)
            ->and($waiting->first()->last_error)->toBe('broker down');

        $this->published->failAfter = PHP_INT_MAX;
        Artisan::call('signature:hub-relay', ['--once' => true]);

        expect(HubOutboxMessage::whereNull('published_at')->count())->toBe(0);
    });

    it('writes nothing to the outbox when events are off', function () {
        config(['signature.hub.events.driver' => 'none']);
        HubOutboxMessage::query()->delete();

        signInWithComputer($this, 'a');

        expect(HubOutboxMessage::count())->toBe(0)
            ->and(Artisan::call('signature:hub-relay', ['--once' => true]))->toBe(1);
    });

    it('prunes published rows past keep_days', function () {
        signInWithComputer($this, 'a');
        Artisan::call('signature:hub-relay', ['--once' => true]);
        $this->travel(8)->days();

        Artisan::call('signature:hub-relay', ['--prune' => true]);

        expect(HubOutboxMessage::count())->toBe(0);
    });
});

it('leaves a session without a sid alone (from before device-bound sessions)', function () {
    $this->actingAs($this->juan)->getJson('/_hub-test/me')->assertOk()->assertJsonPath('user', 42);
    expect(app(HubSessions::class))->toBeInstanceOf(HubSessions::class)
        ->and(WebSessionHandoff::PURPOSE)->toBe('web_session');
});
