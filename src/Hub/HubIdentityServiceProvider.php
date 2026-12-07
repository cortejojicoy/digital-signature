<?php

namespace Kukux\DigitalSignature\Hub;

use Illuminate\Auth\Events\Logout;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Kukux\DigitalSignature\Agent\AgentJobService;
use Kukux\DigitalSignature\Console\Hub\Identity\HubAdminCommand;
use Kukux\DigitalSignature\Console\Hub\Identity\PruneProvisionalCommand;
use Kukux\DigitalSignature\Console\Hub\Sessions\HubRelayCommand;
use Kukux\DigitalSignature\Console\Hub\Webhooks\HubWebhookFeedCommand;
use Kukux\DigitalSignature\Contracts\HubEventPublisher;
use Kukux\DigitalSignature\Contracts\PersonnelDirectory;
use Kukux\DigitalSignature\Events\AgentJobUpdated;
use Kukux\DigitalSignature\Events\DeviceRegistered;
use Kukux\DigitalSignature\Events\DeviceRevoked;
use Kukux\DigitalSignature\Hub\Events\HubEvents;
use Kukux\DigitalSignature\Hub\Events\KafkaHubEventPublisher;
use Kukux\DigitalSignature\Hub\Events\NullHubEventPublisher;
use Kukux\DigitalSignature\Hub\Identity\EloquentPersonnelDirectory;
use Kukux\DigitalSignature\Hub\Identity\Http\Responses\HubLoginResponse;
use Kukux\DigitalSignature\Hub\Identity\IdentityService;
use Kukux\DigitalSignature\Hub\Identity\Listeners\HandleIdentityAgentJobs;
use Kukux\DigitalSignature\Hub\Sessions\HubSessions;
use Kukux\DigitalSignature\Hub\Sessions\Http\Middleware\EnsureHubSessionActive;
use Kukux\DigitalSignature\Hub\Sessions\Listeners\EndDeviceSessions;
use Kukux\DigitalSignature\Hub\Sessions\Listeners\EndHubSessionOnLogout;
use Kukux\DigitalSignature\Hub\Sessions\Listeners\PublishDevicePaired;
use Kukux\DigitalSignature\Hub\Sessions\WebSessionHandoff;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\SigningDevice;

/**
 * Registered by SignatureServiceProvider only in the matching mode:
 * pair-first onboarding, agent sign-in, identities, transfers and the hub panels (docs/hub/identity.md),
 * and web sessions tied to the paired computer, with their events (docs/hub/sessions.md).
 */
class HubIdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Who works here. The hub app binds its own when its registry isn't
        // a single Eloquent model; bindIf so a provider registered first wins.
        $this->app->bindIf(PersonnelDirectory::class, EloquentPersonnelDirectory::class);

        $this->app->singleton(IdentityService::class);
        $this->app->singleton(HubEvents::class);
        $this->app->singleton(HubSessions::class);

        // Where the relay sends events. bindIf: a host may publish elsewhere.
        $this->app->bindIf(HubEventPublisher::class, fn () => config('signature.hub.events.driver') === 'kafka'
            ? new KafkaHubEventPublisher
            : new NullHubEventPublisher);

        // Every Filament sign-in lands where HubRedirector says (plan 1.8).
        // Filament 4/5 only: the hub panels need ->topbar(false).
        if (interface_exists(\Filament\Auth\Http\Responses\Contracts\LoginResponse::class)) {
            $this->app->bind(\Filament\Auth\Http\Responses\Contracts\LoginResponse::class, HubLoginResponse::class);
        }
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../../routes/hub-web.php');

        // Agent answers to `login` and `transfer` jobs (docs/hub/contracts.md §4).
        Event::listen(AgentJobUpdated::class, HandleIdentityAgentJobs::class);

        $this->bootSessions();

        if ($this->app->runningInConsole()) {
            $this->commands([PruneProvisionalCommand::class, HubAdminCommand::class, HubRelayCommand::class, HubWebhookFeedCommand::class]);

            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                // Abandoned "Pair this computer" accounts (R10).
                $schedule->command('signature:prune-provisional')->hourly()->withoutOverlapping();
                // Published events past hub.events.keep_days.
                $schedule->command('signature:hub-relay --prune')->daily()->withoutOverlapping();

                // A stuck relay: an error in the log once events wait longer
                // than hub.events.alert_after seconds.
                if (config('signature.hub.events.driver', 'none') === 'kafka') {
                    $schedule->command('signature:hub-relay --check')->everyFiveMinutes()->withoutOverlapping();
                }
            });
        }
    }

    /** Web sessions tied to the paired computer (docs/hub/sessions.md). */
    protected function bootSessions(): void
    {
        // Every web request outside the panels (OAuth authorize, Livewire,
        // the landing's scripts); HubPanels adds it to the panels' own stacks.
        $this->app->make(Router::class)->pushMiddlewareToGroup('web', EnsureHubSessionActive::class);

        // The HTTP kernel copies its own middleware groups onto the router
        // when it is built, replacing the router's. Where it is built after
        // this provider boots (Laravel 13 / Testbench 11), the push above is
        // lost, so the kernel's copy of `web` gets it too.
        $appendToKernel = static function ($kernel): void {
            if ($kernel instanceof HttpKernel && isset($kernel->getMiddlewareGroups()['web'])) {
                $kernel->appendMiddlewareToGroup('web', EnsureHubSessionActive::class);
            }
        };

        if ($this->app->resolved(HttpKernelContract::class)) {
            $appendToKernel($this->app->make(HttpKernelContract::class));
        } else {
            $this->app->afterResolving(HttpKernelContract::class, $appendToKernel);
        }

        Event::listen(Logout::class, EndHubSessionOnLogout::class);
        Event::listen(DeviceRevoked::class, EndDeviceSessions::class);
        Event::listen(DeviceRegistered::class, PublishDevicePaired::class);

        // "Open in browser": the completed web_session job carries its link.
        AgentJobService::onComplete(
            WebSessionHandoff::PURPOSE,
            fn (AgentJob $job, SigningDevice $device) => $this->app->make(WebSessionHandoff::class)->issue($job, $device),
        );
    }
}
