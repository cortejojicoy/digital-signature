<?php

namespace Kukux\DigitalSignature;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Kukux\DigitalSignature\Console\InstallCommand;
use Kukux\DigitalSignature\Events\DeviceRevoked;
use Kukux\DigitalSignature\Events\SignatoryTurnReached;
use Kukux\DigitalSignature\Listeners\CloseDeviceWork;
use Kukux\DigitalSignature\Listeners\SendSignatureRequestedNotification;
use Kukux\DigitalSignature\Console\ReleaseAgentComputer;
use Kukux\DigitalSignature\Drivers\Certificates\CfsslDriver;
use Kukux\DigitalSignature\Drivers\Certificates\OpenSslDriver;
use Kukux\DigitalSignature\Drivers\PdfSigners\FpdiDriver;
use Kukux\DigitalSignature\Drivers\PdfSigners\TcpdfDriver;
use Kukux\DigitalSignature\Filament\Actions\ActionResolver;
use Kukux\DigitalSignature\Filament\Actions\HeaderActionResolver;
use Kukux\DigitalSignature\Filament\Actions\RequestSignaturesResolver;
use Kukux\DigitalSignature\Filament\Actions\RequestSignaturesTableResolver;
use Kukux\DigitalSignature\Filament\Pages\PdfTemplateDesignerResolver;
use Kukux\DigitalSignature\Filament\Pages\PdfTemplateSignerResolver;
use Kukux\DigitalSignature\Filament\Pages\SignatureInboxResolver;
use Kukux\DigitalSignature\Filament\Actions\DownloadDocumentOfRecordResolver;
use Kukux\DigitalSignature\Filament\Actions\RouteForSignaturesResolver;
use Kukux\DigitalSignature\Filament\Actions\ViewDocumentHistoryResolver;
use Kukux\DigitalSignature\Filament\Actions\ViewDocumentOfRecordResolver;
use Kukux\DigitalSignature\Filament\Resources\ResourceResolver;
use Kukux\DigitalSignature\Filament\Livewire\SignatureLauncher;
use Kukux\DigitalSignature\Filament\Livewire\SigningDevices;
use Kukux\DigitalSignature\Http\Controllers\Agent\AgentController;
use Kukux\DigitalSignature\Http\Controllers\Agent\AgentWebController;
use Kukux\DigitalSignature\Http\Controllers\DeviceController;
use Kukux\DigitalSignature\Http\Controllers\DocumentOfRecordController;
use Kukux\DigitalSignature\Http\Controllers\DocumentVerificationController;
use Kukux\DigitalSignature\Http\Middleware\AuthenticateAgent;
use Kukux\DigitalSignature\Http\Middleware\EnsureAgentVersion;
use Kukux\DigitalSignature\Http\Controllers\DeviceFingerprintController;
use Kukux\DigitalSignature\Http\Controllers\PdfTemplateDesignerController;
use Kukux\DigitalSignature\Http\Controllers\PdfTemplatePreviewController;
use Kukux\DigitalSignature\Http\Controllers\PdfTemplateSignerController;
use Kukux\DigitalSignature\Http\Controllers\SignatureAssetController;
use Kukux\DigitalSignature\Http\Controllers\SignatureDocumentController;
use Kukux\DigitalSignature\Http\Controllers\SignatureVerificationController;
use Kukux\DigitalSignature\Security\CrlValidator;
use Kukux\DigitalSignature\Security\DeviceRegistry;
use Kukux\DigitalSignature\Security\DocumentIntegrity;
use Kukux\DigitalSignature\Security\DuplicateSignatureGuard;
use Kukux\DigitalSignature\Security\PngMetaEmbedder;
use Kukux\DigitalSignature\Security\SignatureMetadataService;
use Kukux\DigitalSignature\Drivers\PdfSigners\Contracts\PdfSignerDriver;
use Kukux\DigitalSignature\Services\AutoAffixService;
use Kukux\DigitalSignature\Services\CertificateService;
use Kukux\DigitalSignature\Pdf\PdfPageRasterizer;
use Kukux\DigitalSignature\Services\PdfSignerService;
use Kukux\DigitalSignature\Services\PdfTemplateRegistry;
use Kukux\DigitalSignature\Services\SignatoryRouter;
use Kukux\DigitalSignature\Services\SignatureManager;
use Kukux\DigitalSignature\Services\SigningSessionManager;
use Kukux\DigitalSignature\Signatories\SignatoryResolverFactory;
use Kukux\DigitalSignature\Contracts\DocumentOfRecordGate;
use Kukux\DigitalSignature\Contracts\SignatoryUserMapper;
use Kukux\DigitalSignature\DocumentOfRecord\DefaultDocumentOfRecordGate;
use Kukux\DigitalSignature\DocumentOfRecord\DocumentOfRecordResolver;
use Kukux\DigitalSignature\Services\DocumentRegistry;
use Kukux\DigitalSignature\Services\DocumentRouter;
use Kukux\DigitalSignature\Signatories\IdentityUserMapper;
use Kukux\DigitalSignature\Client\ClientServiceProvider;
use Kukux\DigitalSignature\Contracts\DeferredPdfSigner as DeferredPdfSignerContract;
use Kukux\DigitalSignature\Contracts\DigestSigner;
use Kukux\DigitalSignature\Drivers\PdfSigners\DeferredPdfSigner;
use Kukux\DigitalSignature\Hub\Cms\CmsSigner;
use Kukux\DigitalSignature\Hub\HubApiServiceProvider;
use Kukux\DigitalSignature\Hub\HubIdentityServiceProvider;
use Kukux\DigitalSignature\Support\FeatureAccess;
use Kukux\DigitalSignature\Support\SignatureMode;
use Livewire\Livewire;

class SignatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/signature.php', 'signature');

        // Alias every version-split component to its v3 or v4/v5 implementation
        // BEFORE anything references a canonical name (panel registration, the
        // plugin, host-app imports). Each of these classes has a base class or a
        // property that changed between Filament majors — see
        // Filament\Support\ComponentResolver and docs/signatory-routing.md §8.
        foreach ([
            ResourceResolver::class,
            ActionResolver::class,
            HeaderActionResolver::class,
            RequestSignaturesResolver::class,
            RequestSignaturesTableResolver::class,
            PdfTemplateDesignerResolver::class,
            PdfTemplateSignerResolver::class,
            SignatureInboxResolver::class,
            RouteForSignaturesResolver::class,
            ViewDocumentOfRecordResolver::class,
            DownloadDocumentOfRecordResolver::class,
            ViewDocumentHistoryResolver::class,
        ] as $resolver) {
            $resolver::registerAlias();
        }

        $this->app->singleton(CertificateService::class, function () {
            $driver = match (config('signature.cert_driver')) {
                'cfssl'  => new CfsslDriver(config('signature.cfssl')),
                default  => new OpenSslDriver(config('signature.openssl')),
            };
            return new CertificateService($driver);
        });

        // Bound separately from the service so callers can inspect the driver's
        // capabilities — SigningSessionManager asks whether it can do true
        // incremental (PAdES) signing before accepting that mode.
        $this->app->singleton(PdfSignerDriver::class, function () {
            return match (config('signature.pdf_driver')) {
                'tcpdf'  => new TcpdfDriver(),
                default  => new FpdiDriver(),
            };
        });

        $this->app->singleton(PdfSignerService::class, function ($app) {
            return new PdfSignerService($app->make(PdfSignerDriver::class));
        });

        // Security services
        $this->app->singleton(DuplicateSignatureGuard::class);
        $this->app->singleton(DocumentIntegrity::class);
        $this->app->singleton(CrlValidator::class);
        $this->app->singleton(PngMetaEmbedder::class);

        // SignatureMetadataService needs the current Request — bind as scoped
        // so it gets a fresh instance per HTTP request (correct IP / UA).
        $this->app->scoped(SignatureMetadataService::class, function ($app) {
            return new SignatureMetadataService(
                $app->make(PngMetaEmbedder::class),
                $app->make('request'),
            );
        });

        // Scoped for the same reason: it reads the session, and memoises the
        // device it resolved for the rest of the request only.
        $this->app->scoped(DeviceRegistry::class);

        $this->app->singleton(PdfTemplateRegistry::class);

        // Who may use each gated feature. Scoped: the rules are read once per
        // request, and a long-running worker never serves another request's.
        $this->app->scoped(FeatureAccess::class);

        // Signatory routing. The factory is a singleton because the plugin's
        // resolveSignatoriesUsing() override is registered onto it at panel
        // boot and must be visible to every later lookup.
        $this->app->singleton(SignatoryResolverFactory::class);

        // How a tagged person becomes a login. Apps whose records tag
        // Personnel/Employee rows bind their own (see SignatoryUserMapper);
        // bindIf so an app provider that registers first still wins.
        $this->app->bindIf(SignatoryUserMapper::class, IdentityUserMapper::class);

        // Documents an app routes for signatures (config('signature.documents')).
        $this->app->singleton(DocumentRegistry::class);
        $this->app->singleton(DocumentRouter::class);
        $this->app->singleton(DocumentOfRecordResolver::class);
        $this->app->bindIf(DocumentOfRecordGate::class, DefaultDocumentOfRecordGate::class);

        $this->app->singleton(SignatoryRouter::class, function ($app) {
            return new SignatoryRouter(
                $app->make(PdfTemplateRegistry::class),
                $app->make(SignatoryResolverFactory::class),
            );
        });

        $this->app->singleton(SigningSessionManager::class, function ($app) {
            return new SigningSessionManager(
                $app->make(PdfTemplateRegistry::class),
                $app->make(SignatoryRouter::class),
                $app->make(SignatureManager::class),
                $app->make(DocumentIntegrity::class),
            );
        });

        $this->app->singleton(AutoAffixService::class, function ($app) {
            return new AutoAffixService($app->make(SigningSessionManager::class));
        });

        $this->app->singleton(PdfPageRasterizer::class, function () {
            return new PdfPageRasterizer(
                dpi: (int) config('signature.designer.dpi', 144),
            );
        });

        $this->app->singleton(SignatureManager::class, function ($app) {
            return new SignatureManager(
                $app->make(CertificateService::class),
                $app->make(PdfSignerService::class),
                $app->make(DuplicateSignatureGuard::class),
                $app->make(CrlValidator::class),
                $app->make(DocumentIntegrity::class),
                $app->make(SignatureMetadataService::class),
            );
        });

        // Hash-only signing (docs/hub/deferred-signing.md): the hub turns a
        // digest into a CMS; a client stamps and later injects it.
        $this->app->bindIf(DigestSigner::class, CmsSigner::class);
        $this->app->bindIf(DeferredPdfSignerContract::class, DeferredPdfSigner::class);

        // Hub and client mode live in their own providers so standalone
        // installs never load them (docs/hub/index.md).
        match (SignatureMode::current()) {
            SignatureMode::HUB => array_map(fn (string $p) => $this->app->register($p), [
                HubApiServiceProvider::class,
                HubIdentityServiceProvider::class,
            ]),
            SignatureMode::CLIENT => $this->app->register(ClientServiceProvider::class),
            default => null,
        };
    }

    public function boot(): void
    {
        // Run straight from the package, unless the host has published its
        // own copy: a published file carries a new timestamp, so the migrator
        // would treat the two as different migrations and run both.
        if ($this->app->runningInConsole() && ! $this->migrationsArePublished()) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }

        $this->loadViewsFrom(__DIR__ . '/../resources/views', 'signature');

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class, ReleaseAgentComputer::class]);

            $this->hintInstallAfterPackageDiscovery();
        }

        // Tell each signatory when a document is ready for them.
        Event::listen(SignatoryTurnReached::class, SendSignatureRequestedNotification::class);

        // An unpaired computer's waiting jobs and re-pairings end with it,
        // whoever unpaired it (agent, web, admin release, transfer).
        Event::listen(DeviceRevoked::class, CloseDeviceWork::class);

        // The floating launcher. Registered here rather than in the plugin so
        // the component resolves on any panel the render hook fires for, and
        // so a host that mounts <livewire:kukux-digital-signature.launcher />
        // in its own layout can do so without the plugin.
        if (class_exists(Livewire::class)) {
            Livewire::component('kukux-digital-signature.launcher', SignatureLauncher::class);
            Livewire::component('kukux-digital-signature.signing-devices', SigningDevices::class);
        }

        // Register templates declared in config. Runtime registration via the
        // plugin or container can add more on top of this baseline.
        $configured = (array) config('signature.templates', []);
        if ($configured !== []) {
            $this->app->make(PdfTemplateRegistry::class)->registerMany($configured);
        }

        // The documents the app routes, by key. Class-strings: built on first use.
        $documents = (array) config('signature.documents', []);
        if ($documents !== []) {
            $this->app->make(DocumentRegistry::class)->registerMany($documents);
        }

        // Routing and document-of-record wording. Publish to override it
        // app-wide: lang/vendor/signature/{locale}/routing.php.
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'signature');

        $this->registerDeviceAndAgentRoutes();

        $this->registerSharedRoutes();

        $this->registerPublishing();
    }

    /**
     * Browser device keys, pairing and the desktop agent. Not in client mode:
     * there the hub holds every device and the agent pairs with it alone.
     */
    protected function registerDeviceAndAgentRoutes(): void
    {
        if (SignatureMode::isClient()) {
            return;
        }

        // Route for receiving the browser device fingerprint and storing it in session
        Route::post('/signature/device-fingerprint', [DeviceFingerprintController::class, 'store'])
            ->middleware(['web'])
            ->name('signature.device-fingerprint');

        // Signing-device key attestation — see DeviceController. `web` only,
        // like the endpoints below, with the controller checking auth itself.
        Route::prefix('signature/devices')
            ->middleware(['web', 'throttle:60,1,signature-devices'])
            ->name('signature.devices.')
            ->group(function () {
                Route::post('challenge', [DeviceController::class, 'challenge'])->name('challenge');
                Route::post('attest', [DeviceController::class, 'attest'])->name('attest');
                Route::patch('{uuid}', [DeviceController::class, 'update'])->whereUuid('uuid')->name('update');
                Route::delete('{uuid}', [DeviceController::class, 'destroy'])->whereUuid('uuid')->name('destroy');
            });

        // Desktop agent (Kukux Sign Agent). Deliberately NOT in the `web`
        // group: the agent has no cookies, so CSRF would refuse every POST.
        // Its trust comes from pairing codes, key proofs and AuthenticateAgent.
        // Wire contract: digital-signature-agent/docs/protocol.md.
        Route::prefix('signature/agent')
            ->middleware([EnsureAgentVersion::class])
            ->name('signature.agent.')
            ->group(function () {
                Route::post('pairings/lookup', [AgentController::class, 'lookup'])
                    ->middleware('throttle:10,1,signature-agent-lookup')->name('pairings.lookup');
                Route::post('pairings/{pairing}/claim', [AgentController::class, 'claim'])
                    ->whereUuid('pairing')->middleware('throttle:20,1,signature-agent-claim')->name('pairings.claim');
                Route::post('pairings/{pairing}/poll', [AgentController::class, 'poll'])
                    ->whereUuid('pairing')->middleware('throttle:120,1,signature-agent-poll')->name('pairings.poll');

                Route::middleware([AuthenticateAgent::class, 'throttle:120,1,signature-agent'])->group(function () {
                    Route::get('status', [AgentController::class, 'status'])->name('status');
                    Route::delete('device', [AgentController::class, 'unpair'])->name('device');
                    Route::post('jobs/{job}/claim', [AgentController::class, 'claimJob'])->whereUuid('job')->name('jobs.claim');
                    Route::post('jobs/{job}/complete', [AgentController::class, 'completeJob'])->whereUuid('job')->name('jobs.complete');
                    Route::post('jobs/{job}/reject', [AgentController::class, 'rejectJob'])->whereUuid('job')->name('jobs.reject');
                    Route::post('presence/{check}', [AgentController::class, 'presence'])->whereUuid('check')->name('presence');
                });
            });

    }

    protected function registerSharedRoutes(): void
    {
        // The browser waiting on an approval. Session-authenticated. Kept in
        // client mode: there the job is the hub's, and AgentWebController
        // asks the hub for its status.
        Route::prefix('signature/agent-web')
            ->middleware(['web', 'throttle:120,1,signature-agent-web'])
            ->name('signature.agent.web.')
            ->group(function () {
                Route::get('jobs/{uuid}', [AgentWebController::class, 'job'])->whereUuid('uuid')->name('job');
                Route::post('skip', [AgentWebController::class, 'skip'])->name('skip');
                // "Is this the paired computer?" — see AgentPresenceService.
                Route::post('presence', [AgentWebController::class, 'startPresence'])->name('presence.start');
                Route::get('presence/{uuid}', [AgentWebController::class, 'presence'])->whereUuid('uuid')->name('presence');
            });

        // Signed-URL endpoint that streams signature images from the (typically
        // private) storage disk. The `signed` middleware enforces the URL's
        // HMAC + expiry — see Signature::getTemporaryImageUrl() for the
        // generator side.
        Route::get('/signature/assets/{digitalSignature:uuid}', [SignatureAssetController::class, 'show'])
            ->middleware(['web', 'signed'])
            ->name('signature.asset');

        // What the QR printed on a signed page resolves to.
        //
        // Public and unauthenticated on purpose: it is scanned by whoever is
        // holding the paper — an auditor, a receiving office — and requiring
        // an account would make it useless to exactly those people. The
        // controller's docblock covers what it does and does not disclose.
        Route::get('/signature/verify/{uuid}', [SignatureVerificationController::class, 'show'])
            ->middleware(['web'])
            ->name('signature.verify');

        // Verify a whole PDF: the page fingerprints and checks it in the
        // browser, then asks the record by fingerprint. Public, for the same
        // reason as the QR page above. The lookup is not in `web`: it has no
        // session behind it and Kukux Sign Agent calls it without cookies.
        // See DocumentVerificationController.
        Route::get('/signature/verify', [DocumentVerificationController::class, 'page'])
            ->middleware(['web'])
            ->name('signature.verify.document');
        Route::post('/signature/verify/lookup', [DocumentVerificationController::class, 'lookup'])
            ->middleware(['throttle:60,1,signature-verify'])
            ->name('signature.verify.lookup');
        Route::get('/signature/verify/assets/verify.js', [DocumentVerificationController::class, 'script'])
            ->name('signature.verify.script');
        Route::get('/signature/trust/ca.pem', [DocumentVerificationController::class, 'trustAnchor'])
            ->middleware(['throttle:60,1,signature-verify'])
            ->name('signature.verify.trust');

        // The document behind one signature request: read it, then sign it
        // where you put your signature.
        //
        // Same `web`-only middleware as the designer/signer endpoints below,
        // and for the same reason — see that comment. Authorization is the
        // controller's `ownedRequest()`, which matches on the signatory's own
        // user id, so an id from someone else's queue is a 403 rather than a
        // document leak.
        Route::prefix('signature/requests')
            ->middleware(['web'])
            ->name('signature.request.')
            ->group(function () {
                Route::get('{signatureRequest}/meta', [SignatureDocumentController::class, 'meta'])
                    ->whereNumber('signatureRequest')
                    ->name('meta');
                Route::get('{signatureRequest}/document', [SignatureDocumentController::class, 'document'])
                    ->whereNumber('signatureRequest')
                    ->name('document');
                Route::post('{signatureRequest}/sign', [SignatureDocumentController::class, 'sign'])
                    ->whereNumber('signatureRequest')
                    ->name('sign');
            });

        // A routed document's history: its current version, or any one version
        // (the copy a signatory signed). Authorization is the bound
        // DocumentOfRecordGate; see DocumentOfRecordController.
        Route::prefix('signature/documents')
            ->middleware(['web'])
            ->name('signature.documents.')
            ->group(function () {
                Route::get('{session}', [DocumentOfRecordController::class, 'show'])
                    ->whereUuid('session')
                    ->name('show');
                Route::get('{session}/versions/{version}', [DocumentOfRecordController::class, 'version'])
                    ->whereUuid('session')
                    ->whereNumber('version')
                    ->name('version');
            });

        // Placement-designer + signer endpoints.
        //
        // We use only the `web` middleware (not `auth`) because the bare
        // `auth` middleware uses Laravel's default guard, which often
        // differs from the Filament panel's guard. When they differ, an
        // already-logged-in panel user gets redirected to a panel login
        // route that may not exist under that name → 500 with
        // "Route [filament.<panel>.auth.login] not defined".
        //
        // Authorization is enforced inside the controllers via
        // `auth()->id()` checks on the records (signatures must be
        // owned by the current user). The `web` group is sufficient to
        // load the session so `auth()` resolves correctly.
        Route::prefix('signature/pdf-templates')
            ->middleware(['web'])
            ->name('signature.pdf-templates.')
            ->group(function () {
                Route::get('{template}/meta', [PdfTemplateDesignerController::class, 'meta'])
                    ->name('meta');
                Route::get('{template}/pages/{page}', [PdfTemplateDesignerController::class, 'page'])
                    ->whereNumber('page')
                    ->name('page');
                Route::post('{template}/slots/{slot}', [PdfTemplateDesignerController::class, 'save'])
                    ->name('slot.save');

                // Read-only sample, opened from "Apply this signature" in the
                // drawer's Manage signatures.
                Route::get('{template}/preview/meta', [PdfTemplatePreviewController::class, 'meta'])
                    ->name('preview.meta');
                Route::get('{template}/preview/document', [PdfTemplatePreviewController::class, 'document'])
                    ->name('preview.document');

                // End-user signer endpoints. Same prefix because they
                // operate on the same template surface; subroutes are
                // scoped by signature uuid so the URL itself encodes who
                // is signing.
                Route::get('{template}/sign/{signature}/meta', [PdfTemplateSignerController::class, 'meta'])
                    ->name('signer.meta');
                Route::post('{template}/sign/{signature}/finalize', [PdfTemplateSignerController::class, 'finalize'])
                    ->name('signer.finalize');
            });
    }

    protected function registerPublishing(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/signature.php' => config_path('signature.php'),
            ], 'signature-config');

            $this->publishes($this->migrationPublishMap(), 'signature-migrations');

            $this->publishes([
                __DIR__ . '/../resources/views' => resource_path('views/vendor/signature'),
            ], 'signature-views');

            $this->publishes([
                __DIR__ . '/../lang' => $this->app->langPath('vendor/signature'),
            ], 'signature-lang');

            // Publish the bundled JS to public/vendor/digital-signature/.
            // Filament's own asset pipeline (php artisan filament:assets) handles
            // this automatically via FilamentAsset::register() in SignaturePlugin —
            // this publish tag is the manual fallback for projects that don't run
            // filament:assets (e.g. when serving the JS directly without the
            // panel's bundler integration).
            $this->publishes([
                __DIR__ . '/../resources/dist' => public_path('vendor/digital-signature'),
            ], 'signature-assets');
        }
    }

    /**
     * `composer require` can't run a package's own scripts, but every Laravel
     * app runs `php artisan package:discover` right after it. Printing here
     * puts the next step at the bottom of the composer output. Print-only:
     * composer may be running without a terminal.
     */
    protected function hintInstallAfterPackageDiscovery(): void
    {
        Event::listen(CommandFinished::class, function (CommandFinished $event): void {
            if ($event->command !== 'package:discover' || $this->app->environment('production') || self::isSetUp()) {
                return;
            }

            $event->output->writeln('');
            $event->output->writeln('  <bg=blue;fg=white> INFO </> Digital Signature isn\'t set up yet. Run: <options=bold>php artisan signature:install</>');
            $event->output->writeln('');
        });
    }

    /** Whether the app has published the config or run the migration. */
    public static function isSetUp(): bool
    {
        if (is_file(config_path('signature.php'))) {
            return true;
        }

        try {
            return Schema::hasTable('digital_signatures');
        } catch (\Throwable) {
            // No database configured yet: certainly not set up.
            return false;
        }
    }

    /**
     * Build a source-to-destination map for publishing migrations.
     *
     * Each migration is stamped with a fresh, sequential timestamp at publish
     * time so the files (a) don't collide with the host app's existing
     * migrations and (b) run after them. If a host already has a published
     * copy (matched by suffix), the existing destination is reused so
     * re-publishing is idempotent.
     */
    protected function migrationPublishMap(): array
    {
        $sourceDir = __DIR__ . '/../database/migrations';
        $files = glob($sourceDir . '/*.php') ?: [];
        sort($files);

        $map = [];
        $timestamp = time();

        foreach ($files as $index => $sourcePath) {
            $suffix = preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($sourcePath));

            $existing = glob(database_path('migrations/*_' . $suffix)) ?: [];
            if ($existing !== []) {
                $map[$sourcePath] = $existing[0];
                continue;
            }

            $stamp = date('Y_m_d_His', $timestamp + $index);
            $map[$sourcePath] = database_path('migrations/' . $stamp . '_' . $suffix);
        }

        return $map;
    }

    /**
     * Whether every package migration has a published copy in the host app.
     */
    protected function migrationsArePublished(): bool
    {
        foreach (glob(__DIR__ . '/../database/migrations/*.php') ?: [] as $sourcePath) {
            $suffix = preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($sourcePath));

            if ((glob(database_path('migrations/*_' . $suffix)) ?: []) === []) {
                return false;
            }
        }

        return true;
    }
}
