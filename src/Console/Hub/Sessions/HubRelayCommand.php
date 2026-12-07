<?php

namespace Kukux\DigitalSignature\Console\Hub\Sessions;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Kukux\DigitalSignature\Contracts\HubEventPublisher;
use Kukux\DigitalSignature\Models\HubOutboxMessage;
use Throwable;

/**
 * Publishes the hub's session and device events from the outbox
 * (docs/hub/sessions.md, "Kafka"). Run it as a long-lived process next to
 * `hr:consume` (systemd, or a compose service), with
 * SIGNATURE_HUB_EVENTS_DRIVER=kafka.
 *
 *   php artisan signature:hub-relay            until stopped
 *   php artisan signature:hub-relay --once     one pass, then stop
 *   php artisan signature:hub-relay --prune    delete rows published more
 *                                              than hub.events.keep_days ago
 *   php artisan signature:hub-relay --check    fail (and log an error) when an
 *                                              event has waited longer than
 *                                              hub.events.alert_after seconds
 *
 * In order, oldest first, and it stops a pass at the first failure: a later
 * event for the same person must never overtake an earlier one (a
 * session.started arriving after its session.revoked would sign someone in
 * again). The failed row is retried on the next pass, so delivery is at
 * least once; consumers skip an event id they have seen.
 */
class HubRelayCommand extends Command
{
    protected $signature = 'signature:hub-relay
        {--once : Publish what is waiting, then stop}
        {--prune : Only delete published rows older than hub.events.keep_days}
        {--check : Only check that nothing has waited longer than hub.events.alert_after}
        {--sleep=1 : Seconds to wait when nothing is waiting}';

    protected $description = 'Publish the hub\'s session and device events from the outbox to Kafka';

    private bool $stopping = false;

    public function handle(HubEventPublisher $publisher): int
    {
        if ($this->option('prune')) {
            return $this->prune();
        }

        if ($this->option('check')) {
            return $this->check();
        }

        if (config('signature.hub.events.driver', 'none') !== 'kafka') {
            $this->components->error('Hub events are off. Set SIGNATURE_HUB_EVENTS_DRIVER=kafka to relay them.');

            return self::FAILURE;
        }

        $this->listenForSignals();

        $sleep = max(0, (int) $this->option('sleep'));
        $published = 0;

        do {
            [$sent, $failed] = $this->pass($publisher);
            $published += $sent;

            if ($this->option('once')) {
                break;
            }

            // Nothing waiting, or a failure: wait before the next pass.
            if (($sent === 0 || $failed) && ! $this->stopping) {
                sleep($failed ? max(5, $sleep) : $sleep);
            }
        } while (! $this->stopping);

        $this->components->info("Published {$published} event(s).");

        return self::SUCCESS;
    }

    /**
     * @return array{0: int, 1: bool}  Published, and whether a row failed.
     */
    private function pass(HubEventPublisher $publisher): array
    {
        $rows = HubOutboxMessage::query()
            ->whereNull('published_at')
            ->orderBy('id')
            ->limit(max(1, (int) config('signature.hub.events.batch', 100)))
            ->get();

        $sent = 0;

        foreach ($rows as $row) {
            try {
                $publisher->publish($row->topic, $row->message_key, (array) $row->payload);
            } catch (Throwable $e) {
                $row->update(['attempts' => $row->attempts + 1, 'last_error' => Str::limit($e->getMessage(), 1000)]);
                $this->components->warn("Could not publish {$row->type} {$row->event_id}: {$e->getMessage()}");

                return [$sent, true];
            }

            $row->update(['published_at' => now(), 'attempts' => $row->attempts + 1, 'last_error' => null]);
            $sent++;

            if ($this->stopping) {
                break;
            }
        }

        return [$sent, false];
    }

    private function prune(): int
    {
        $days = max(1, (int) config('signature.hub.events.keep_days', 7));

        $deleted = HubOutboxMessage::query()
            ->whereNotNull('published_at')
            ->where('published_at', '<', now()->subDays($days))
            ->delete();

        $this->components->info("Deleted {$deleted} published event(s) older than {$days} day(s).");

        return self::SUCCESS;
    }

    /** Scheduled every five minutes with Kafka on: a relay that died, or a broker it can't reach. */
    private function check(): int
    {
        $oldest = HubOutboxMessage::query()->whereNull('published_at')->orderBy('id')->first();
        $after = max(1, (int) config('signature.hub.events.alert_after', 120));

        if (! $oldest || $oldest->created_at === null || $oldest->created_at->gt(now()->subSeconds($after))) {
            $waiting = HubOutboxMessage::query()->whereNull('published_at')->count();
            $this->components->info("Relay is keeping up ({$waiting} waiting).");

            return self::SUCCESS;
        }

        $waiting = HubOutboxMessage::query()->whereNull('published_at')->count();
        $age = (int) $oldest->created_at->diffInSeconds(now(), true);

        logger()->error('Hub events are not being published: is signature:hub-relay running, and can it reach Kafka?', [
            'waiting' => $waiting,
            'oldest_event' => $oldest->event_id,
            'oldest_seconds' => $age,
            'last_error' => $oldest->last_error,
        ]);
        $this->components->error("{$waiting} event(s) waiting; the oldest for {$age}s.".($oldest->last_error ? " Last error: {$oldest->last_error}" : ''));

        return self::FAILURE;
    }

    /** Finish the row in hand on SIGTERM / SIGINT, so the supervisor's restart doesn't publish it twice. */
    private function listenForSignals(): void
    {
        if (! function_exists('pcntl_async_signals')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->stopping = true);
        pcntl_signal(SIGINT, fn () => $this->stopping = true);
    }
}
