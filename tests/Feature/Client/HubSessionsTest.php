<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Kukux\DigitalSignature\Client\HubClientSessions;
use Kukux\DigitalSignature\Models\HubClientSession;
use Kukux\DigitalSignature\Tests\Feature\Client\ClientTestCase;
use Kukux\DigitalSignature\Tests\Support\TestUser;

/**
 * Client mode: a sign-in from the hub follows its hub session
 * (docs/hub/sessions.md, "In each app"). When the hub says it ended, by Kafka
 * (signature:hub-consume) or webhook, this app signs that browser out too.
 */
uses(ClientTestCase::class);

const HUB_SID = 'hs_01JZZZZZZZZZZZZZZZZZZZZZZZ';

beforeEach(function () {
    $this->setUpClient();

    Route::middleware('web')->get('/_client-test/me', fn () => response()->json(['user' => auth()->id()]));
});

/** "Sign in with UPLB Signature", with the hub's token response naming its session. */
function signInFromHub($test, ?string $sid = HUB_SID): void
{
    $start = $test->get('/signature/hub/login');
    parse_str((string) parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);

    $test->fakeHub([
        'hub.test/signature/hub/oauth/token' => Http::response(array_filter([
            'access_token' => 'person-token', 'token_type' => 'Bearer', 'expires_in' => 3600, 'sub' => 'p-juan',
            'sid' => $sid, 'device' => $sid ? 'dev-uuid-1' : null,
        ])),
        'hub.test/signature/hub/userinfo' => Http::response(['sub' => 'p-juan', 'name' => 'Juan Dela Cruz', 'email' => 'juan-dela-cruz@up.edu.ph']),
        'hub.test/signature/hub/api/v1/people/*/signature' => Http::response(['error' => 'no_signature', 'message' => 'None.'], 404),
    ]);

    $test->get('/signature/hub/callback?code=c&state='.$query['state'])->assertRedirect();
}

function hubSessionEvent(string $type = 'session.revoked', string $id = '01JEVENT0000000000000000001', string $reason = 'device_unpaired'): array
{
    return ['id' => $id, 'type' => $type, 'version' => 1, 'occurred_at' => now()->toIso8601ZuluString(), 'sub' => 'p-juan', 'sid' => HUB_SID, 'device_uuid' => 'dev-uuid-1', 'reason' => $reason, 'app' => 'hub'];
}

it('remembers which hub session a sign-in came from', function () {
    $this->linkedUser(11, 'p-juan');

    signInFromHub($this);

    $row = HubClientSession::sole();
    expect($row->sid)->toBe(HUB_SID)
        ->and($row->sub)->toBe('p-juan')
        ->and($row->user_id)->toBe(11)
        ->and($row->device_uuid)->toBe('dev-uuid-1')
        ->and(session(HubClientSessions::SESSION_KEY))->toBe(HUB_SID);
});

it('signs the browser out once the hub session ends', function () {
    $this->linkedUser(11, 'p-juan');
    signInFromHub($this);
    $this->getJson('/_client-test/me')->assertJsonPath('user', 11);

    expect(app(HubClientSessions::class)->handle(hubSessionEvent()))->toBeTrue();

    $this->getJson('/_client-test/me')->assertStatus(401)->assertJsonPath('error', 'session_ended');
    $this->assertGuest();
    expect(HubClientSession::sole()->end_reason)->toBe('device_unpaired');
});

it('handles an event id once, however often it arrives', function () {
    $this->linkedUser(11, 'p-juan');
    signInFromHub($this);
    $sessions = app(HubClientSessions::class);

    expect($sessions->handle(hubSessionEvent()))->toBeTrue()
        ->and($sessions->handle(hubSessionEvent()))->toBeFalse()
        ->and($sessions->handle(['type' => 'device.paired', 'sid' => HUB_SID]))->toBeFalse();
});

it('takes the same event as a webhook', function () {
    $this->linkedUser(11, 'p-juan');
    signInFromHub($this);

    $data = hubSessionEvent('session.ended', reason: 'signed_out');
    unset($data['type']);
    $this->webhook('session.ended', $data)->assertOk();

    expect(HubClientSession::sole()->ended_at)->not->toBeNull();

    // The same event again by Kafka: already handled.
    expect(app(HubClientSessions::class)->handle(hubSessionEvent('session.ended')))->toBeFalse();
});

it('leaves sign-ins without a hub session alone', function () {
    $this->linkedUser(11, 'p-juan');
    signInFromHub($this, sid: null);

    expect(HubClientSession::count())->toBe(0);
    $this->getJson('/_client-test/me')->assertJsonPath('user', 11);

    $this->actingAs(TestUser::find(11))->getJson('/_client-test/me')->assertOk()->assertJsonPath('user', 11);
});
