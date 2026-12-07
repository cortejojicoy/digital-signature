<?php

namespace Kukux\DigitalSignature\Console\Hub\Api;

use Illuminate\Console\Command;
use Kukux\DigitalSignature\Models\HubApp;

/**
 * How an app hears about the hub's broadcast events (docs/hub/sessions.md,
 * "Webhooks from Kafka"):
 *
 *   php artisan signature:hub-app-delivery performance kafka
 *       the app runs signature:hub-consume with SIGNATURE_HUB_CONSUME_SIGNATURES=true;
 *       the hub stops sending it signature.*, person.separated and session.* webhooks
 *
 *   php artisan signature:hub-app-delivery performance webhooks
 *       back to webhooks (the default)
 *
 * sign_request.completed always goes as a webhook: it answers that app's own
 * request and isn't on a topic. While hub events are off
 * (SIGNATURE_HUB_EVENTS_DRIVER=none) every app gets webhooks, whatever this says.
 */
class HubAppDeliveryCommand extends Command
{
    protected $signature = 'signature:hub-app-delivery
        {client_id : The app\'s client id}
        {mode? : webhooks or kafka (omit to show the current one)}';

    protected $description = 'Choose whether an app gets the hub\'s events as webhooks or reads them from Kafka';

    public function handle(): int
    {
        $app = HubApp::query()->where('client_id', (string) $this->argument('client_id'))->first();

        if (! $app) {
            $this->components->error("No app with client id \"{$this->argument('client_id')}\".");

            return self::FAILURE;
        }

        $mode = $this->argument('mode');

        if ($mode === null) {
            $this->components->twoColumnDetail($app->name, $app->reads_kafka ? 'kafka' : 'webhooks');

            return self::SUCCESS;
        }

        if (! in_array($mode, ['webhooks', 'kafka'], true)) {
            $this->components->error('The mode is webhooks or kafka.');

            return self::FAILURE;
        }

        $app->update(['reads_kafka' => $mode === 'kafka']);

        $this->components->info("{$app->name} now gets the hub's events ".($mode === 'kafka' ? 'from Kafka (signature:hub-consume).' : 'as webhooks.'));

        if ($mode === 'kafka' && config('signature.hub.events.driver', 'none') !== 'kafka') {
            $this->components->warn('Hub events are off here, so it keeps getting webhooks until SIGNATURE_HUB_EVENTS_DRIVER=kafka.');
        }

        return self::SUCCESS;
    }
}
