<?php

use Illuminate\Support\Facades\Http;
use Kukux\DigitalSignature\Hub\Events\HubEvents;
use Kukux\DigitalSignature\Hub\Webhooks\HubNotifier;
use Kukux\DigitalSignature\Hub\Webhooks\KafkaWebhookFeed;
use Kukux\DigitalSignature\Models\HubHolder;
use Kukux\DigitalSignature\Models\HubOutboxMessage;
use Kukux\DigitalSignature\Models\HubWebhook;
use Kukux\DigitalSignature\Tests\Feature\Hub\Api\HubApiEnvironment;

/*
 * Phase 4 (docs/hub/sessions.md, "Webhooks from Kafka"): the broadcast
 * events go to the signature topic too; apps that read Kafka get no webhook
 * for them; with webhooks_from = kafka the webhooks are written by
 * signature:hub-webhook-feed from the topics, once per event.
 */

uses(HubApiEnvironment::class);

beforeEach(function () {
    $this->setUpHubApi();
    Http::fake(['*' => Http::response('', 200)]);
    config(['signature.hub.events.driver' => 'kafka', 'signature.hub.events.webhooks' => true]);

    $this->performance = $this->registerApp()['app'];
    $this->sims = $this->registerApp('sims')['app'];
    HubHolder::link($this->performance->id, 'p-juan');
    HubHolder::link($this->sims->id, 'p-juan');
});

/** The relay would publish this: the outbox row's message. */
function publishedMessage(string $type): array
{
    return (array) HubOutboxMessage::query()->where('type', $type)->latest('id')->firstOrFail()->payload;
}

it('publishes signature events to the signature topic, keyed by the person', function () {
    app(HubNotifier::class)->signatureRevoked('p-juan', 'lost');

    $row = HubOutboxMessage::query()->sole();

    expect($row->topic)->toBe('SIGNATURE_HUB.LIVE.signature')
        ->and($row->message_key)->toBe('p-juan')
        ->and($row->type)->toBe('signature.revoked')
        ->and($row->payload)->toMatchArray(['type' => 'signature.revoked', 'version' => 1, 'sub' => 'p-juan', 'reason' => 'lost', 'app' => 'hub'])
        // And, with webhooks from the hub (the default), the webhooks as before.
        ->and(HubWebhook::query()->pluck('app_id')->sort()->values()->all())->toBe([$this->performance->id, $this->sims->id]);
});

it('publishes nothing while hub events are off', function () {
    config(['signature.hub.events.driver' => 'none']);

    app(HubNotifier::class)->personSeparated('p-juan');

    expect(HubOutboxMessage::query()->count())->toBe(0)
        ->and(HubWebhook::query()->count())->toBe(2);
});

it('sends no broadcast webhook to an app that reads Kafka', function () {
    $this->performance->update(['reads_kafka' => true]);

    app(HubNotifier::class)->personSeparated('p-juan');
    app(HubEvents::class)->record('session', 'session.revoked', 'p-juan', 42, ['sid' => 'hs_01J', 'device_uuid' => 'dev-1', 'reason' => 'device_unpaired']);

    expect(HubWebhook::query()->pluck('app_id')->unique()->all())->toBe([$this->sims->id]);
});

it('still sends webhooks to an app that reads Kafka while hub events are off', function () {
    config(['signature.hub.events.driver' => 'none']);
    $this->performance->update(['reads_kafka' => true]);

    app(HubNotifier::class)->personSeparated('p-juan');

    expect(HubWebhook::query()->count())->toBe(2);
});

describe('webhooks from Kafka', function () {
    beforeEach(fn () => config(['signature.hub.events.webhooks_from' => 'kafka']));

    it('writes no webhook as the event happens', function () {
        app(HubNotifier::class)->personSeparated('p-juan');
        app(HubEvents::class)->record('session', 'session.revoked', 'p-juan', 42, ['sid' => 'hs_01J', 'device_uuid' => 'dev-1', 'reason' => 'device_unpaired']);

        expect(HubWebhook::query()->count())->toBe(0)
            ->and(HubOutboxMessage::query()->pluck('type')->all())->toBe(['person.separated', 'session.revoked']);
    });

    it('writes the same webhooks from the topic, once per event', function () {
        $this->signer();
        app(HubNotifier::class)->signatureUpdated('p-juan');
        $message = publishedMessage('signature.updated');

        $feed = app(KafkaWebhookFeed::class);

        expect($feed->handle($message))->toBe(2)
            ->and($feed->handle($message))->toBe(0)
            ->and(HubWebhook::query()->count())->toBe(2);

        // The data the hub sent before Kafka: no envelope.
        expect(HubWebhook::query()->first()->payload)->toBe(array_diff_key($message, array_flip(HubEvents::ENVELOPE)))
            ->and(HubWebhook::query()->first()->payload)->toHaveKeys(['sub', 'uuid', 'image_sha256'])
            ->and(HubWebhook::query()->first()->event)->toBe('signature.updated');
    });

    it('writes session webhooks with the session event data', function () {
        app(HubEvents::class)->record('session', 'session.ended', 'p-juan', 42, ['sid' => 'hs_01J', 'device_uuid' => 'dev-1', 'reason' => 'signed_out']);
        $message = publishedMessage('session.ended');

        expect(app(KafkaWebhookFeed::class)->handle($message))->toBe(2);

        $payload = HubWebhook::query()->first()->payload;
        expect($payload)->toBe(HubEvents::sessionWebhookData($message))
            ->and($payload)->toHaveKeys(['id', 'sid', 'reason'])
            ->not->toHaveKeys(['type', 'version']);
    });

    it('skips apps that read Kafka, events apps don\'t get, and messages without an id', function () {
        $this->performance->update(['reads_kafka' => true]);
        app(HubNotifier::class)->personSeparated('p-juan');
        $message = publishedMessage('person.separated');
        $feed = app(KafkaWebhookFeed::class);

        expect($feed->handle($message))->toBe(1)
            ->and(HubWebhook::query()->sole()->app_id)->toBe($this->sims->id)
            ->and($feed->handle(['type' => 'device.paired', 'id' => '01JX', 'sub' => 'p-juan']))->toBe(0)
            ->and($feed->handle(['type' => 'person.separated', 'sub' => 'p-juan']))->toBe(0)
            ->and(HubWebhook::query()->count())->toBe(1);
    });

    it('needs Kafka on to take effect', function () {
        config(['signature.hub.events.driver' => 'none']);

        app(HubNotifier::class)->personSeparated('p-juan');

        expect(HubWebhook::query()->count())->toBe(2);
    });
});

describe('commands', function () {
    it('chooses how an app gets its events', function () {
        $this->artisan('signature:hub-app-delivery', ['client_id' => 'performance', 'mode' => 'kafka'])->assertSuccessful();
        expect($this->performance->fresh()->reads_kafka)->toBeTrue();

        $this->artisan('signature:hub-app-delivery', ['client_id' => 'performance'])
            ->expectsOutputToContain('kafka')
            ->assertSuccessful();

        $this->artisan('signature:hub-app-delivery', ['client_id' => 'performance', 'mode' => 'webhooks'])->assertSuccessful();
        expect($this->performance->fresh()->reads_kafka)->toBeFalse();

        $this->artisan('signature:hub-app-delivery', ['client_id' => 'performance', 'mode' => 'carrier-pigeon'])->assertFailed();
        $this->artisan('signature:hub-app-delivery', ['client_id' => 'nobody', 'mode' => 'kafka'])->assertFailed();
    });

    it('registers an app that reads Kafka', function () {
        $this->artisan('signature:hub-app', ['client_id' => 'amp', 'name' => 'AMP', '--redirect' => ['https://amp.uplb.test/signature/hub/callback'], '--kafka' => true])
            ->expectsOutputToContain('from Kafka')
            ->assertSuccessful();

        expect(\Kukux\DigitalSignature\Models\HubApp::query()->where('client_id', 'amp')->sole()->reads_kafka)->toBeTrue();
    });

    it('refuses to run the feed unless both settings are on', function () {
        config(['signature.hub.events.webhooks_from' => 'hub']);
        $this->artisan('signature:hub-webhook-feed', ['--max' => 1])->assertFailed();

        config(['signature.hub.events.driver' => 'none', 'signature.hub.events.webhooks_from' => 'kafka']);
        $this->artisan('signature:hub-webhook-feed', ['--max' => 1])->assertFailed();
    });

    it('checks that the relay keeps up', function () {
        config(['signature.hub.events.alert_after' => 120]);
        $this->artisan('signature:hub-relay', ['--check' => true])->assertSuccessful();

        app(HubNotifier::class)->personSeparated('p-juan');
        $this->artisan('signature:hub-relay', ['--check' => true])->assertSuccessful();

        $this->travel(3)->minutes();
        $this->artisan('signature:hub-relay', ['--check' => true])
            ->expectsOutputToContain('waiting')
            ->assertFailed();

        HubOutboxMessage::query()->update(['published_at' => now()]);
        $this->artisan('signature:hub-relay', ['--check' => true])->assertSuccessful();
    });
});
