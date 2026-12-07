<?php

use Illuminate\Support\Facades\Storage;
use Kukux\DigitalSignature\Client\HubSignatureEvents;
use Kukux\DigitalSignature\Models\HubEvent;
use Kukux\DigitalSignature\Tests\Feature\Client\ClientTestCase;

/**
 * Client mode, phase 4: an app that reads the hub's signature topic
 * (SIGNATURE_HUB_CONSUME_SIGNATURES) does what the webhooks would, once per
 * event id.
 */
uses(ClientTestCase::class);

beforeEach(function () {
    $this->setUpClient();
    $this->user = $this->linkedUser();
});

function signatureTopicMessage(string $type, array $data, string $id = '01JSIGEVENT000000000000001'): array
{
    return ['id' => $id, 'type' => $type, 'version' => 1, 'occurred_at' => now()->toIso8601ZuluString(), ...$data, 'app' => 'hub'];
}

it('revokes the mirror on person.separated from the topic, once', function () {
    $mirror = $this->mirror($this->user->id);
    $events = app(HubSignatureEvents::class);

    expect($events->handle(signatureTopicMessage('person.separated', ['sub' => 'p-juan'])))->toBeTrue()
        ->and($mirror->fresh()->status)->toBe('revoked');
    Storage::disk('testing')->assertMissing($mirror->image_path);

    // Redelivered: skipped, even if the mirror came back meanwhile.
    $mirror->refresh()->update(['status' => 'active']);
    expect($events->handle(signatureTopicMessage('person.separated', ['sub' => 'p-juan'])))->toBeFalse()
        ->and($mirror->fresh()->status)->toBe('active')
        ->and(HubEvent::query()->where('event_id', '01JSIGEVENT000000000000001')->count())->toBe(1);
});

it('revokes the named signature on signature.revoked', function () {
    $mirror = $this->mirror($this->user->id);

    app(HubSignatureEvents::class)->handle(signatureTopicMessage('signature.revoked', ['sub' => 'p-juan', 'uuid' => $mirror->hub_uuid, 'reason' => 'lost']));

    expect($mirror->fresh()->status)->toBe('revoked');
});

it('ignores session and unknown events, and messages without an id', function () {
    $events = app(HubSignatureEvents::class);

    expect($events->handle(signatureTopicMessage('session.revoked', ['sub' => 'p-juan', 'sid' => 'hs_01J'])))->toBeFalse()
        ->and($events->handle(signatureTopicMessage('device.paired', ['sub' => 'p-juan'])))->toBeFalse()
        ->and($events->handle(['type' => 'person.separated', 'sub' => 'p-juan']))->toBeFalse()
        ->and(HubEvent::query()->count())->toBe(0);
});

it('lets a failed event be retried', function () {
    $this->app->instance(\Kukux\DigitalSignature\Client\HubWebhookHandler::class, Mockery::mock(\Kukux\DigitalSignature\Client\HubWebhookHandler::class, function ($mock) {
        $mock->shouldReceive('handle')->once()->andThrow(new RuntimeException('boom'));
        $mock->shouldReceive('handle')->once();
    }));
    $events = app(HubSignatureEvents::class);

    expect(fn () => $events->handle(signatureTopicMessage('person.separated', ['sub' => 'p-juan'])))->toThrow(RuntimeException::class)
        ->and(HubEvent::query()->count())->toBe(0)
        ->and($events->handle(signatureTopicMessage('person.separated', ['sub' => 'p-juan'])))->toBeTrue();
});
