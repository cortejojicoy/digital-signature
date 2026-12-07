<?php

namespace Kukux\DigitalSignature;

use Filament\Contracts\Plugin;
use Filament\Panel;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Filament\View\PanelsRenderHook;
use Kukux\DigitalSignature\Contracts\PdfTemplate;
use Kukux\DigitalSignature\Contracts\SignableDocument;
use Kukux\DigitalSignature\Services\DocumentRegistry;
use Closure;
use Kukux\DigitalSignature\Filament\Pages\PdfTemplateDesigner;
use Kukux\DigitalSignature\Filament\Pages\PdfTemplateSigner;
use Kukux\DigitalSignature\Filament\Pages\SignatureInbox;
use Kukux\DigitalSignature\Signatories\SignatoryResolverFactory;
use Kukux\DigitalSignature\Filament\Resources\SignatureResource;
use Kukux\DigitalSignature\Services\PdfTemplateRegistry;
use Kukux\DigitalSignature\Hub\Filament\HubPanels;
use Kukux\DigitalSignature\Support\SignatureMode;
use Kukux\DigitalSignature\Support\ViewerAssets;

class SignaturePlugin implements Plugin
{
    protected bool $registerResource = true;

    protected ?string $navigationIcon = null;   // null = fall back to config

    protected ?string $navigationGroup = null;

    protected ?int $navigationSort = null;

    protected ?string $navigationLabel = null;

    /** @var array<int|string, PdfTemplate|class-string<PdfTemplate>|array<string, mixed>> */
    protected array $templates = [];

    /** @var array<string, class-string<SignableDocument>|SignableDocument> */
    protected array $documents = [];

    protected ?Closure $signatoryResolver = null;

    protected ?bool $registerInbox = null;

    protected ?bool $registerLauncher = null;

    /** Hub mode: which of the hub's two panels this is (null = neither). */
    protected ?string $hubPanel = null;

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    public static function make(): static
    {
        return app(static::class);
    }

    public function getId(): string
    {
        return 'signature';
    }

    // -------------------------------------------------------------------------
    // Fluent configuration
    // -------------------------------------------------------------------------

    /**
     * Set the navigation icon for the Signatures resource.
     * Defaults to config('signature.resource.navigation_icon').
     *
     * Example: ->navigationIcon('heroicon-o-pencil')
     */
    public function navigationIcon(string $icon): static
    {
        $this->navigationIcon = $icon;

        return $this;
    }

    /**
     * Place the resource under a navigation group.
     * Pass null to remove grouping.
     *
     * Example: ->navigationGroup('Documents')
     */
    public function navigationGroup(?string $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    /**
     * Control the position of the resource in the sidebar.
     *
     * Example: ->navigationSort(10)
     */
    public function navigationSort(?int $sort): static
    {
        $this->navigationSort = $sort;

        return $this;
    }

    /**
     * Override the navigation label shown in the sidebar.
     *
     * Example: ->navigationLabel('Document Signatures')
     */
    public function navigationLabel(?string $label): static
    {
        $this->navigationLabel = $label;

        return $this;
    }

    /**
     * Prevent the SignatureResource from being registered.
     * Useful when you want to provide your own resource.
     */
    public function withoutResource(): static
    {
        $this->registerResource = false;

        return $this;
    }

    /**
     * Register PdfTemplate implementations the placement designer and
     * "apply signature to PDF" flows should know about. Stacks on top
     * of templates already declared in config('signature.templates').
     * Accepts the same shapes as the config: classes, instances, and
     * key => array Blade templates.
     *
     * @param iterable<int|string, PdfTemplate|class-string<PdfTemplate>|array<string, mixed>> $templates
     *
     * Example:
     *   SignaturePlugin::make()->templates([
     *       \App\Pdf\DtrTemplate::class,
     *       'payslip' => ['view' => 'pdf.payslip', 'slots' => ['employee']],
     *   ])
     */
    public function templates(iterable $templates): static
    {
        foreach ($templates as $key => $template) {
            // A string key is a Blade template's key and must survive: the
            // registry builds the template from it.
            if (is_string($key)) {
                $this->templates[$key] = $template;

                continue;
            }

            $this->templates[] = $template;
        }

        return $this;
    }

    /**
     * Register the documents this panel routes for signatures, by key. Stacks
     * on top of config('signature.documents').
     *
     * @param iterable<string, class-string<SignableDocument>|SignableDocument> $documents
     *
     * Example:
     *   SignaturePlugin::make()->documents([
     *       'dtr' => \App\Signatures\DtrDocument::class,
     *   ])
     */
    public function documents(iterable $documents): static
    {
        foreach ($documents as $key => $document) {
            $this->documents[$key] = $document;
        }

        return $this;
    }

    /**
     * Install a global signatory resolver, taking precedence over each slot's
     * own `signatory` binding.
     *
     * Receives ($record, $slot) and may return null to defer back to the
     * slot's declared binding — so this is useful for special-casing one role
     * without having to reimplement the rest.
     *
     * Example — route everything through an org-chart service:
     *
     *   SignaturePlugin::make()->resolveSignatoriesUsing(
     *       fn ($record, $slot) => app(OrgChart::class)->holderOf($slot->role(), $record),
     *   )
     */
    public function resolveSignatoriesUsing(?Closure $callback): static
    {
        $this->signatoryResolver = $callback;

        return $this;
    }

    /**
     * Keep the "Awaiting my signature" inbox page off this panel. The page is
     * still routable; it just isn't registered here.
     */
    public function withoutInbox(): static
    {
        $this->registerInbox = false;

        return $this;
    }

    public function withInbox(bool $condition = true): static
    {
        $this->registerInbox = $condition;

        return $this;
    }

    /**
     * Keep the floating launcher off this panel. The inbox page and the
     * Signatures resource then return to the sidebar, because
     * launcher.replaces_navigation only suppresses navigation while there is a
     * launcher to replace it with — turning the launcher off must never leave
     * a panel with no way to reach either.
     */
    public function withoutFloatingLauncher(): static
    {
        $this->registerLauncher = false;

        return $this;
    }

    public function withFloatingLauncher(bool $condition = true): static
    {
        $this->registerLauncher = $condition;

        return $this;
    }

    /** Has this panel's plugin instance been told either way? */
    public function hasLauncherOverride(): bool
    {
        return $this->registerLauncher !== null;
    }

    public function wantsLauncher(): bool
    {
        return $this->registerLauncher ?? (bool) config('signature.launcher.enabled', true);
    }

    /**
     * Hub mode: make this the person panel (path "/", no topbar, no sidebar):
     * the landing page with "Pair this computer", "Who are you?" and the
     * Profile. No launcher, no inbox, no Signatures resource. The panel
     * provider adds ->topbar(false)->navigation(false). See docs/hub/panels.md.
     */
    public function hubPersonPanel(): static
    {
        $this->hubPanel = 'person';

        return $this;
    }

    /**
     * Hub mode: make this the admin panel (default Filament layout with a
     * sidebar), for super_admin: Personnel, Pending claims, Audit log, Apps.
     */
    public function hubAdminPanel(): static
    {
        $this->hubPanel = 'admin';

        return $this;
    }

    public function getHubPanel(): ?string
    {
        return $this->hubPanel;
    }

    // -------------------------------------------------------------------------
    // Getters (used by SignatureResource to read resolved values)
    // -------------------------------------------------------------------------

    public function getNavigationIcon(): string
    {
        return $this->navigationIcon
            ?? config('signature.resource.navigation_icon', 'heroicon-o-pencil-square');
    }

    public function getNavigationGroup(): ?string
    {
        return $this->navigationGroup
            ?? config('signature.resource.navigation_group');
    }

    public function getNavigationSort(): ?int
    {
        $sort = $this->navigationSort ?? config('signature.resource.navigation_sort');

        return $sort !== null ? (int) $sort : null;
    }

    public function getNavigationLabel(): string
    {
        return $this->navigationLabel
            ?? config('signature.resource.navigation_label', 'Signatures');
    }

    // -------------------------------------------------------------------------
    // Filament lifecycle
    // -------------------------------------------------------------------------

    public function register(Panel $panel): void
    {
        // The hub's two panels are assembled by Hub\Filament\HubPanels.
        if ($this->hubPanel !== null) {
            HubPanels::register($panel, $this);

            return;
        }

        // Client mode: a session that came from a hub session ends with it
        // (docs/hub/sessions.md). Persistent, so Livewire requests check too.
        if (SignatureMode::isClient()) {
            $panel->authMiddleware([\Kukux\DigitalSignature\Client\Http\Middleware\EnsureHubSessionLive::class], isPersistent: true);
        }

        // Client mode: a person's signature is managed only at the hub, so the
        // Signatures resource is never registered here (docs/hub/client.md).
        if ($this->registerResource && config('signature.resource.enabled', true) && ! SignatureMode::isClient()) {
            $panel->resources([SignatureResource::class]);
        }

        if ($this->templates !== []) {
            app(PdfTemplateRegistry::class)->registerMany($this->templates);
        }

        if ($this->documents !== []) {
            app(DocumentRegistry::class)->registerMany($this->documents);
        }

        if ($this->signatoryResolver !== null) {
            app(SignatoryResolverFactory::class)->overrideUsing($this->signatoryResolver);
        }

        // Register the placement designer page so /signature-templates/{key}/design
        // resolves on this panel. The page itself has shouldRegisterNavigation = false;
        // host apps link to it from their own UI (e.g. a "Design layout" header action).
        $pages = [PdfTemplateDesigner::class, PdfTemplateSigner::class];

        // Unlike the other two, the inbox IS a navigation destination — it's
        // where a signatory finds the documents waiting on them.
        if ($this->registerInbox ?? config('signature.inbox.enabled', true)) {
            $pages[] = SignatureInbox::class;
        }

        $panel->pages($pages);

        FilamentAsset::register([
            Js::make('signature-plugin', __DIR__ . '/../resources/dist/digital-signature.js'),

            // Published, but never auto-injected. The viewer bundle carries
            // pdf.js and is fetched by the lazy island the first time somebody
            // opens a document; the worker is only ever loaded by pdf.js
            // itself. Registering them here is what gives them stable,
            // versioned URLs under `filament:assets` — and what keeps the
            // worker local instead of on a CDN an offline panel cannot reach.
            Js::make(ViewerAssets::BUNDLE_ID, __DIR__ . '/../resources/dist/digital-signature-pdf-viewer.js')
                ->loadedOnRequest(),
            Js::make(ViewerAssets::WORKER_ID, __DIR__ . '/../resources/dist/digital-signature-pdf.worker.js')
                ->loadedOnRequest(),
        ], 'kukux/digital-signature');

        // Endpoints for the browser's device-key attestation. Rendered only
        // for a signed-in user, so the script stays idle everywhere else.
        $panel->renderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => $this->deviceAttestationMeta(),
        );

        // The launcher is mounted through a panel render hook rather than a
        // navigation item: it has to be reachable from whatever page the
        // signatory happens to be on, which is the whole point of it.
        if ($this->wantsLauncher()) {
            $panel->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): string => view('signature::filament.launcher')->render(),
            );
        }
    }

    protected function deviceAttestationMeta(): string
    {
        // Client mode registers no device routes: the hub holds devices.
        if (SignatureMode::isClient() || ! config('signature.devices.enabled', true) || ! auth()->check()) {
            return '';
        }

        $config = json_encode([
            'challengeUrl' => route('signature.devices.challenge'),
            'attestUrl'    => route('signature.devices.attest'),
        ]);

        return '<meta name="kukux-signature-devices" content="'.e($config).'">';
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
