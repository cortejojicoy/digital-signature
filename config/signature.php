<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Certificate driver
    |--------------------------------------------------------------------------
    | Supported: "openssl", "cfssl"
    */
    'cert_driver' => env('SIGNATURE_CERT_DRIVER', 'openssl'),

    'openssl' => [
        'digest_alg'       => 'sha256',
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
        'cert_lifetime'    => 3650, // days
        'ca_cert_path'     => storage_path('app/certs/ca.crt'),
        'ca_key_path'      => storage_path('app/certs/ca.key'),
    ],

    'cfssl' => [
        'host'    => env('CFSSL_HOST', 'http://localhost:8888'),
        'profile' => env('CFSSL_PROFILE', 'client'),
    ],

    /*
    |--------------------------------------------------------------------------
    | PDF signer driver
    |--------------------------------------------------------------------------
    | Supported: "fpdi", "tcpdf"
    */
    'pdf_driver' => env('SIGNATURE_PDF_DRIVER', 'fpdi'),

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    */
    'storage_disk'     => env('SIGNATURE_DISK', 'local'),
    'certs_path'       => 'certs',        // relative to disk root
    'signatures_path'  => 'signatures',   // raw signature images
    'signed_docs_path' => 'signed-docs',  // completed PDFs

    // Minutes a signature image preview link stays valid. Cloud disks sign
    // their own URLs; `local` falls back to a signed package route.
    'preview_url_ttl'  => 5,

    /*
    |--------------------------------------------------------------------------
    | Public verification page
    |--------------------------------------------------------------------------
    | GET /signature/verify/{uuid}: answers whether a signature reference is
    | real and still stands.
    |
    | Deliberately public. It is opened by whoever is holding the document —
    | an auditor, a receiving office, a counterparty — and requiring an account
    | would make it useless to exactly those people.
    |
    | It discloses only what the page they are holding already shows: the
    | signer's name, their role, when they signed, and whether the signature
    | still stands. Not the document, not the file, not the signer's email, not
    | the other signatories. An unknown reference and a revoked one produce the
    | same answer, so it cannot be used to probe whether a reference ever
    | existed.
    |
    | Turn it off if your documents never leave an authenticated context.
    |
    | document_lookup: GET /signature/verify, "drop a PDF here". The browser
    | fingerprints the file and checks its embedded signature itself; only the
    | SHA-256 is sent (POST /signature/verify/lookup), never the file. The
    | answer says whether those bytes are a version this system issued, and
    | for each slot who signed it and when: again, only what the holder's
    | copy already shows. Off with `enabled` too.
    */
    'verify' => [
        'enabled'         => env('SIGNATURE_VERIFY_ENABLED', true),
        'document_lookup' => env('SIGNATURE_VERIFY_DOCUMENT_LOOKUP', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signature caption
    |--------------------------------------------------------------------------
    | The text drawn beside each stamped signature, following the example in
    | COA Circular No. 2021-006, IV.C.13 — the signatory's full name next to
    | an image of their handwritten signature:
    |
    |     [signature]  Digitally signed
    |                  by Juan DelaCruz
    |                  Date: 2020.05.21
    |                  19:37:33 +08'00'
    |
    | The text is drawn at a FIXED size (font_pt) whatever size the box is, so
    | resizing a placement scales the signature image only. It steps down only
    | when a box is too small to hold it, never below min_font_pt, and the
    | name is never truncated.
    |
    | Everything is carved OUT of the placement rectangle; the stamp never
    | grows past the box a signatory or the form gave it.
    |
    | date_format / time_format: PHP formats for the two date lines. The UTC
    | offset is always appended to the time as PDF readers print it (+08'00').
    |
    | timezone: the zone the time is shown in. Null uses the app's timezone;
    | set 'Asia/Manila' to print Philippine time regardless.
    */
    'caption' => [
        'enabled'     => env('SIGNATURE_CAPTION_ENABLED', true),
        'label'       => env('SIGNATURE_CAPTION_LABEL', 'Digitally signed'),
        'font_pt'     => env('SIGNATURE_CAPTION_FONT', 7),
        'min_font_pt' => env('SIGNATURE_CAPTION_MIN_FONT', 4),
        'line_height' => env('SIGNATURE_CAPTION_LINE_HEIGHT', 1.15),
        'gap'         => env('SIGNATURE_CAPTION_GAP', 3),
        'date_format' => env('SIGNATURE_CAPTION_DATE_FORMAT', 'Y.m.d'),
        'time_format' => env('SIGNATURE_CAPTION_TIME_FORMAT', 'H:i:s'),
        'timezone'    => env('SIGNATURE_CAPTION_TIMEZONE'),

        /** @var array{0:int,1:int,2:int} RGB for the caption text. */
        'color' => [0, 0, 0],
    ],

    /*
    |--------------------------------------------------------------------------
    | Hashing
    |--------------------------------------------------------------------------
    */
    'hash_algo' => 'sha256',

    /*
    |--------------------------------------------------------------------------
    | Image constraints (client + server validated)
    |--------------------------------------------------------------------------
    */
    'image' => [
        'max_kb'        => 512,
        'allowed_mimes' => ['image/png', 'image/jpeg'],
        'canvas_width'  => 600,
        'canvas_height' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    */
    'queue'            => env('SIGNATURE_QUEUE', 'default'),
    'queue_connection' => env('SIGNATURE_QUEUE_CONNECTION', null),

    /*
    |--------------------------------------------------------------------------
    | Timestamp Authority (TSA) — RFC 3161
    |--------------------------------------------------------------------------
    | When set, TCPDF will request a trusted timestamp from this endpoint and
    | embed it inside the PKCS#7 signature block.  This proves the document
    | was signed at a specific point in time, independently of the server clock.
    |
    | Leave null to disable.  Free public TSAs:
    |   https://freetsa.org/tsr
    |   http://timestamp.digicert.com
    */
    'tsa' => [
        'url' => env('SIGNATURE_TSA_URL', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | PDF Templates
    |--------------------------------------------------------------------------
    | Host apps register signable PDF templates here. The plugin uses them
    | as targets in the placement designer and "apply signature to PDF" flows.
    |
    | Two registration styles — pick whichever fits:
    |
    | 1) Config-only (plug-and-play). Just point at a Blade view + declare
    |    the slots your signature lives in. Requires barryvdh/laravel-dompdf
    |    or a custom PdfRenderer.
    |
    |    'templates' => [
    |        'dtr' => [
    |            'label'         => 'Daily Time Record',
    |            'view'          => 'pdf.dtr',
    |            'sample_data'   => ['user' => ['name' => 'Sample User']],
    |            'data_resolver' => fn ($record) => ['record' => $record],
    |            'slots'         => ['employee', 'in_charge'],
    |            // or, with metadata:
    |            // 'slots' => [
    |            //     'employee'  => ['label' => 'Employee', 'required' => true],
    |            //     'in_charge' => ['label' => 'In Charge', 'required' => true],
    |            // ],
    |        ],
    |    ],
    |
    | 2) Full class. Implement PdfTemplate yourself when you need a custom
    |    renderer, conditional slots, or domain-aware sample data.
    |
    |    'templates' => [
    |        \App\Pdf\DtrTemplate::class,
    |    ],
    |
    | Both styles can be mixed in one array. You can also add templates at
    | runtime via SignaturePlugin::make()->templates([...]) or
    | app(PdfTemplateRegistry::class)->register(...).
    */
    'templates' => [
        //
    ],

    /*
    |--------------------------------------------------------------------------
    | Signable documents
    |--------------------------------------------------------------------------
    | The documents this app routes for signatures, by key. Each is a class
    | implementing Contracts\SignableDocument (extend
    | Documents\AbstractSignableDocument): which template it renders with,
    | how to find or create its record, and any checks of its own. Routing
    | itself is the package's DocumentRouter, shared by every document.
    |
    | Class-strings, not closures, so `config:cache` keeps working; they are
    | built through the container, so they can depend on app services.
    |
    |    'documents' => [
    |        'dtr' => \App\Signatures\DtrDocument::class,
    |    ],
    |
    | Route one with RouteForSignaturesAction::make()->document('dtr'), or
    | app(DocumentRouter::class)->route('dtr', $subject, $context).
    | See docs/integration/index.md.
    */
    'documents' => [
        //
    ],

    /*
    |--------------------------------------------------------------------------
    | Placement designer
    |--------------------------------------------------------------------------
    | The PDF Template Designer rasterizes the sample PDF at this DPI to
    | produce the page preview. Higher = sharper but slower and larger
    | cache files. 144 is a good balance for screen preview.
    */
    'designer' => [
        'dpi' => env('SIGNATURE_DESIGNER_DPI', 144),
    ],

    /*
    |--------------------------------------------------------------------------
    | Admin Resource
    |--------------------------------------------------------------------------
    | When enabled, a SignatureResource is automatically registered on the
    | Filament panel via SignaturePlugin.  The navigation appearance can be
    | changed here or overridden at runtime with the plugin's fluent API:
    |
    |   SignaturePlugin::make()
    |       ->navigationIcon('heroicon-o-pencil-square')
    |       ->navigationGroup('Documents')
    |       ->navigationSort(10)
    |
    | Set SIGNATURE_RESOURCE_ENABLED=false to hide the resource entirely.
    */
    'resource' => [
        'enabled'          => env('SIGNATURE_RESOURCE_ENABLED', true),
        'navigation_icon'  => env('SIGNATURE_RESOURCE_ICON', 'heroicon-o-pencil-square'),
        'navigation_group' => env('SIGNATURE_RESOURCE_GROUP', null),
        'navigation_sort'  => env('SIGNATURE_RESOURCE_SORT', null),
        'navigation_label' => env('SIGNATURE_RESOURCE_LABEL', 'Signatures'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Filament version
    |--------------------------------------------------------------------------
    | Normally detected from Composer's installed-versions manifest. Set this
    | only to force a specific branch (3, 4, or 5) — e.g. in a test suite that
    | needs to exercise the v3 component classes on a v5 install.
    */
    'filament_version' => env('SIGNATURE_FILAMENT_VERSION'),

    /*
    |--------------------------------------------------------------------------
    | Signing sessions (multi-signatory documents)
    |--------------------------------------------------------------------------
    | A session owns one document through N signatures. Opening one freezes
    | the rendered PDF so later signatories sign the same bytes the first one
    | did — without that, each signature would land on a fresh render and
    | erase the stamps before it.
    |
    | sequence_mode:
    |   'sequential' — signatories must sign in SlotDefinition::$order.
    |                  This is what "Prepared by → Attested by → Noted by" wants.
    |   'parallel'   — any assigned signatory may sign at any time.
    |
    | expires_after_days: sessions older than this stop accepting signatures.
    |   Null disables expiry.
    */
    'sessions' => [
        'sequence_mode'         => env('SIGNATURE_SEQUENCE_MODE', 'sequential'),
        'expires_after_days'    => env('SIGNATURE_SESSION_EXPIRY_DAYS'),
        'notification_channels' => ['mail'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Multi-signature mode
    |--------------------------------------------------------------------------
    | How several signatures end up on one PDF.
    |
    | 'progressive' (default)
    |     Each signatory's signature is stamped onto the previous signatory's
    |     output and the document is re-signed with THEIR certificate. The
    |     finished PDF shows every visible signature, and the database holds a
    |     verifiable hash chain (signature N's document_hash == signature N-1's
    |     signed_document_hash). Caveat, stated plainly: because FPDI/TCPDF
    |     rebuild the file on every pass, only the MOST RECENT PKCS#7 block
    |     survives inside the PDF. Readers show one cryptographic signature,
    |     not N.
    |
    | 'incremental'
    |     True PAdES: each signature is appended as an incremental update and
    |     every earlier signature stays cryptographically valid, so a reader
    |     shows N distinct signers. Requires a driver implementing
    |     Kukux\DigitalSignature\Contracts\SupportsIncrementalSigning —
    |     neither bundled driver can, because FPDI rewrites the document. The
    |     session fails loudly rather than silently degrading.
    |
    | Pick 'incremental' when the legal requirement is N independently
    | verifiable signer certificates. 'progressive' is right when the bar is a
    | visible signature block plus tamper-evidence and a full audit trail.
    */
    'multi_signature' => [
        'mode' => env('SIGNATURE_MULTI_MODE', 'progressive'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Auto-affix (consent model)
    |--------------------------------------------------------------------------
    | Whether a signature may be applied while its owner is not present in
    | the request. Automation can remove the effort of signing; it must never
    | remove the consent.
    |
    | 'approval' (default, safest)
    |     Never auto-signs. Routing still finds the right person and
    |     pre-places their signature, and the inbox brings the document to
    |     them — but the PKCS#7 block is produced in their own authenticated
    |     request. No new trust assumptions over single-signer signing.
    |
    | 'delegated'
    |     Auto-signs only where the signatory has created a SignatureDelegation
    |     covering this template and role. Grants are scoped, expiring,
    |     revocable, and can only be created by the grantor in their own
    |     session. Understand the trade: a standing grant means the server can
    |     sign as that user for the grant's lifetime.
    |
    | 'implicit'  — UNSAFE, off by default
    |     Treats being tagged on a record as consent to sign it. Anyone who can
    |     edit the record can then cause that person's certificate to sign it.
    |     Requires allow_implicit => true as a second, deliberate acknowledgement.
    |
    | notify: the signatory is told about every auto-affix. Leave this on.
    |     Silent signing is not acceptable even with consent.
    */
    'auto_affix' => [
        'mode'                  => env('SIGNATURE_AUTO_AFFIX_MODE', 'approval'),
        'allow_implicit'        => env('SIGNATURE_ALLOW_IMPLICIT_AFFIX', false),
        'notify'                => env('SIGNATURE_AUTO_AFFIX_NOTIFY', true),
        'default_grant_days'    => env('SIGNATURE_GRANT_DAYS', 365),
        'notification_channels' => ['mail'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Signature inbox
    |--------------------------------------------------------------------------
    | The "Awaiting my signature" page the plugin registers on each panel.
    | Set navigation => false to keep the page routable but out of the sidebar.
    */
    'inbox' => [
        'enabled'          => env('SIGNATURE_INBOX_ENABLED', true),
        'navigation'       => env('SIGNATURE_INBOX_NAV', true),
        'navigation_label' => env('SIGNATURE_INBOX_LABEL', 'Awaiting my signature'),
        'navigation_icon'  => env('SIGNATURE_INBOX_ICON', 'heroicon-o-inbox-arrow-down'),
        'navigation_group' => env('SIGNATURE_INBOX_GROUP'),
        'navigation_sort'  => env('SIGNATURE_INBOX_SORT'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Floating launcher
    |--------------------------------------------------------------------------
    | A floating button, pinned to a corner of every panel page, that opens a
    | slide-over with the documents waiting on the signed-in user and their
    | signature library. It exists because signing is an interruption, not a
    | destination: a signatory arrives on some other page, and the work that
    | needs them should come to that page rather than make them find a sidebar
    | item under whatever navigation group the host app happened to choose.
    |
    | replaces_navigation: with the launcher on, the inbox page and the
    |   Signatures resource stop registering sidebar/topbar items — the
    |   launcher is the entry point and two of them is clutter. Both pages stay
    |   routable, and the slide-over links to them. Set this to false to have
    |   the launcher AND the navigation items.
    |
    | poll_seconds: how often the badge count refreshes while a page is open.
    |   0 disables polling (the count is then only as fresh as the page).
    |
    | color: the button's background. Null uses a neutral that reads on light
    |   and dark themes; set a brand hex to match your panel. This is a plain
    |   hex rather than a Filament color token because the CSS custom-property
    |   format for those changed between Filament majors, and a launcher that
    |   renders invisible on one of the three supported versions is worse than
    |   one that isn't brand-coloured by default.
    |
    | avoid_overlap: a plugin does not own the corner it is dropped into. Host
    |   apps put chat widgets, cookie bars, "back to top" buttons and their own
    |   FABs in exactly the same place, and a package that plants itself on top
    |   of one is a package that gets uninstalled. With this on, the button
    |   measures what is already pinned in its corner when the page loads and
    |   stacks itself clear of it, re-measuring when the viewport changes or
    |   another widget mounts late. Turn it off only if the probing itself
    |   causes trouble; prefer `offset` to place the button by hand.
    |
    | width: how wide the slide-over is on desktop. It holds the signatory's
    |   queue, their signature library and — once a document is opened — the PDF
    |   itself, so the default is wide enough to actually read a page rather
    |   than the narrow notification rail this started as. Any CSS length; the
    |   panel never exceeds the viewport, and below 640px it goes full-bleed
    |   regardless.
    |
    | manage_width: how wide the slide-over grows while "Manage signatures" or
    |   "All documents I've signed" is open. Same rules as `width`.
    |
    | customizable: show a Settings tab in the drawer where each user moves
    |   their own button — corner and offsets — and sees it move as they
    |   choose. Their choice is saved per user and wins over `position` and
    |   `offset` below, which remain the default for everyone who hasn't
    |   chosen. Set false to hide the tab and apply the config to everyone.
    |
    | position: the default corner — bottom-right, bottom-left, top-right or
    |   top-left. Users can change their own from the Settings tab.
    |
    | offset: distance from the corner before any stacking. Any CSS length.
    |
    | gap: pixels left between the button and whatever it stacks above.
    |
    | z_index: the button's layer. The slide-over sits one above it and its
    |   backdrop one below. Raise it if a host overlay covers the button, lower
    |   it if the button covers something that matters more.
    |
    | avoid / ignore: escape hatches for the detector, as CSS selectors.
    |   `avoid` always treats a match as occupying the corner (for widgets that
    |   mount in an iframe or after a long delay); `ignore` never does (for
    |   full-width toast rails and other decorative fixed elements that the
    |   size heuristics do not already rule out).
    */
    'launcher' => [
        'enabled'             => env('SIGNATURE_LAUNCHER_ENABLED', true),
        'replaces_navigation' => env('SIGNATURE_LAUNCHER_REPLACES_NAV', true),
        'position'            => env('SIGNATURE_LAUNCHER_POSITION', 'bottom-right'),
        'icon'                => env('SIGNATURE_LAUNCHER_ICON', 'heroicon-o-pencil-square'),
        'label'               => env('SIGNATURE_LAUNCHER_LABEL', 'Signatures'),
        'color'               => env('SIGNATURE_LAUNCHER_COLOR'),
        'poll_seconds'        => env('SIGNATURE_LAUNCHER_POLL', 60),
        'hide_when_empty'     => env('SIGNATURE_LAUNCHER_HIDE_WHEN_EMPTY', false),
        'width'               => env('SIGNATURE_LAUNCHER_WIDTH', '56rem'),
        'manage_width'        => env('SIGNATURE_LAUNCHER_MANAGE_WIDTH', '72rem'),
        'customizable'        => env('SIGNATURE_LAUNCHER_CUSTOMIZABLE', true),

        'avoid_overlap'       => env('SIGNATURE_LAUNCHER_AVOID_OVERLAP', true),
        'offset'              => [
            'x' => env('SIGNATURE_LAUNCHER_OFFSET_X', '1.5rem'),
            'y' => env('SIGNATURE_LAUNCHER_OFFSET_Y', '1.5rem'),
        ],
        'gap'                 => env('SIGNATURE_LAUNCHER_GAP', 12),
        'z_index'             => env('SIGNATURE_LAUNCHER_Z_INDEX', 40),

        /** @var array<int, string> Selectors always treated as occupying the corner. */
        'avoid'  => [],

        /** @var array<int, string> Selectors never treated as occupying the corner. */
        'ignore' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature access
    |--------------------------------------------------------------------------
    | A super_admin can limit a feature to selected people from the launcher's
    | Settings tab while it's being tested: Route for signatures, Sign
    | document, the placement designer and desktop agent pairing. Every
    | feature is open to everyone until someone changes it there.
    |
    | Who is a super_admin: a User with hasRole(hub.super_admin_role), or
    | HubAccess::superAdminUsing(fn ($user) => ...) for apps without roles.
    |
    | search_columns: the users-table columns searched when picking people.
    */
    'feature_access' => [
        'search_columns' => ['name', 'email'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Image Metadata (machine-binding security)
    |--------------------------------------------------------------------------
    | Every stored signature PNG receives four HMAC-signed tEXt chunks:
    |   Sig-User-Id, Sig-Machine-Hash, Sig-Timestamp, Sig-Hmac
    |
    | enforce_machine_lock: when true, re-uploading a signature image from a
    |   different browser or IP is rejected with MachineBindingException.
    |   When false (default), only the HMAC and user-id are checked.
    */
    'metadata' => [
        'enforce_machine_lock' => env('SIGNATURE_MACHINE_LOCK', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Registered signing devices
    |--------------------------------------------------------------------------
    | Each browser (and, later, each desktop agent) holds a non-extractable
    | key pair. The browser proves possession of the private key to the
    | server, and every signature records the device it was created or used
    | on. See docs/device-registration.md.
    |
    | require:
    |   off      — record the device when there is one, never block
    |   warn     — the same, and the act is logged without a device
    |   enforce  — creating or using a signature needs a verified device
    |
    | usage_policy:
    |   any_registered       — any active device of the owner may use it
    |   creation_device_only — only the device the signature was created on
    |
    | attestation_ttl: seconds a browser's proof of its key stays valid for
    |   the session before the page has to prove it again.
    */
    'devices' => [
        'enabled'               => env('SIGNATURE_DEVICES_ENABLED', true),
        'require'               => env('SIGNATURE_DEVICES_REQUIRE', 'off'),
        'usage_policy'          => env('SIGNATURE_DEVICES_USAGE_POLICY', 'any_registered'),
        'notify_on_new_device'  => env('SIGNATURE_DEVICES_NOTIFY', true),
        'notification_channels' => ['mail'],
        'max_per_user'          => 10,
        'challenge_ttl'         => 120,
        'attestation_ttl'       => 900,

        /*
        | Desktop agent (Kukux Sign Agent): hardware-bound keys in the Secure
        | Enclave / TPM. Wire contract: digital-signature-agent/docs/protocol.md.
        |
        | approval: when a user who has a paired computer signs a document
        |   off      — never ask the agent; the browser device is recorded
        |   prefer   — ask the agent first, with "sign in the browser instead"
        |   enforce  — signing a document requires approval on a paired computer
        |
        | server_id / salt: must stay stable for the installation. Left null,
        |   both are derived from APP_KEY.
        */
        'agent' => [
            'enabled'          => env('SIGNATURE_AGENT_ENABLED', false),
            'approval'         => env('SIGNATURE_AGENT_APPROVAL', 'prefer'),
            'scheme'           => 'kukuxsign',
            'download_url'     => env('SIGNATURE_AGENT_DOWNLOAD_URL', 'https://github.com/cortejojicoy/digital-signature-agent/releases/latest'),
            // Where the agent sends people to manage their signing devices,
            // e.g. to remove the computer their account is paired with.
            // Must be on this app's origin; defaults to the app itself.
            'devices_url'      => env('SIGNATURE_AGENT_DEVICES_URL'),
            'min_version'      => env('SIGNATURE_AGENT_MIN_VERSION', '0.1.0'),
            'require_presence' => env('SIGNATURE_AGENT_REQUIRE_PRESENCE', true),
            'server_id'        => env('SIGNATURE_AGENT_SERVER_ID'),
            'salt'             => env('SIGNATURE_AGENT_SALT'),
            'pairing_ttl'      => 600,
            'job_ttl'          => 300,
            'skip_ttl'         => 120,
            // Under approval = enforce, the signing page checks it's on the
            // paired computer before it offers "Sign here": it opens a
            // kukuxsign://presence link and waits for the agent to report
            // in. checkin_ttl: seconds a check stays open. checkin_valid_for:
            // seconds a confirmed check is remembered for this session.
            'checkin_ttl'       => env('SIGNATURE_AGENT_CHECKIN_TTL', 90),
            'checkin_valid_for' => env('SIGNATURE_AGENT_CHECKIN_VALID_FOR', 900),
            // Device types (Enums\DeviceType) refused at pairing, checked
            // against what the agent detected, which the owner can't change.
            // Virtual machines by default: their keys aren't in a real chip,
            // and clones share one hardware id. Comma-separated; set it empty
            // to allow VMs, e.g. for development in Parallels.
            'blocked_device_types' => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('SIGNATURE_AGENT_BLOCKED_DEVICE_TYPES', 'virtual_machine')),
            ))),
        ],

        /*
        | Agents whose identity key is imported from a certificate file
        | (PKCS#12, e.g. a PNPKI certificate) instead of made in the Secure
        | Enclave / TPM. Off by default: each app opts in. The agent sends the
        | chain; the server checks it here and keeps it on the device.
        |
        | trusted_roots: certificate files (DER or PEM) a chain must end at.
        |   SIGNATURE_AGENT_PKCS12_ROOTS takes comma-separated paths; unset
        |   or blank, the bundled Philippine Root CA - G2 (DICT).
        |
        | revocation: at pairing, and on use once recheck_ttl seconds passed
        |   ocsp_then_crl — the leaf's OCSP responder, else its CRL
        |   crl           — the CRL only
        |   off           — no check; the device records `unknown`
        |
        | unreachable: when neither source answers
        |   allow — go ahead and record `unknown`. A confirmed revocation
        |           is always refused.
        |   deny  — refuse until a source answers
        |
        | subject_binding: how a certificate is tied to the account
        |   none       — the account holder's confirmation on the web
        |   name_match — the certificate's CN must be the user's name
        |                (case, accents and punctuation ignored)
        |   admin_approval is planned but not built: set it and certificate
        |   pairing is refused (`certificates_disabled`).
        |
        | one_device_per_certificate: one active computer per certificate,
        |   across all accounts. A file can be imported anywhere; this keeps
        |   "Used on" meaningful.
        */
        'pkcs12' => [
            'enabled'         => env('SIGNATURE_AGENT_PKCS12', false),
            'trusted_roots'   => array_values(array_filter(array_map(
                'trim',
                explode(',', (string) (env('SIGNATURE_AGENT_PKCS12_ROOTS') ?: \Kukux\DigitalSignature\Security\AgentCertificateValidator::PNPKI_ROOT)),
            ))),
            'revocation'      => env('SIGNATURE_AGENT_PKCS12_REVOCATION', 'ocsp_then_crl'),
            'unreachable'     => env('SIGNATURE_AGENT_PKCS12_UNREACHABLE', 'allow'),
            'recheck_ttl'     => env('SIGNATURE_AGENT_PKCS12_RECHECK_TTL', 86400),
            'subject_binding' => env('SIGNATURE_AGENT_PKCS12_SUBJECT_BINDING', 'none'),
            'one_device_per_certificate' => env('SIGNATURE_AGENT_PKCS12_ONE_DEVICE', true),
        ],

        /*
        | UPLB ID cards (RFID). A user binds their ID card by tapping it on a
        | USB reader at their paired computer; signing jobs can then require
        | a tap of that card. The agent sends only a salted digest of the
        | card's UID, signed together with the job by its identity key. Off
        | by default. Docs: desktop-agent.md#uplb-id-cards-rfid.
        |
        | salt: 32 random bytes, base64url. Sent to agents with each job, so
        |   one card gives a different digest on every installation. Must
        |   stay stable: changing it unbinds every card.
        | pepper: keys the HMAC the database stores instead of the digest.
        |   Never sent, never in the database; treat it like APP_KEY.
        |
        |   php -r 'foreach (["SALT", "PEPPER"] as $k) echo "SIGNATURE_AGENT_RFID_$k=", rtrim(strtr(base64_encode(random_bytes(32)), "+/", "-_"), "="), PHP_EOL;'
        |
        | require_for_signing: signing a document (sign_receipt jobs) needs a
        |   tap of the signer's bound card; signers without one are told to
        |   bind it first.
        | allow_hid_wedge: accept keyboard-type readers as well as PC/SC
        |   ones. They are easier to fake, so they are refused by default.
        | card_label: what the card is called, by the agent ("Tap your UPLB
        |   ID") and on these pages. Trimmed, at most 40 characters.
        */
        'rfid' => [
            'enabled'             => env('SIGNATURE_AGENT_RFID', false),
            'salt'                => env('SIGNATURE_AGENT_RFID_SALT'),
            'pepper'              => env('SIGNATURE_AGENT_RFID_PEPPER'),
            'require_for_signing' => env('SIGNATURE_AGENT_RFID_REQUIRE_FOR_SIGNING', false),
            'allow_hid_wedge'     => env('SIGNATURE_AGENT_RFID_ALLOW_HID_WEDGE', false),
            'card_label'          => env('SIGNATURE_AGENT_RFID_CARD_LABEL', 'UPLB ID'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | CRL Validation (Certificate Revocation List)
    |--------------------------------------------------------------------------
    | When enabled, the CRL Distribution Points embedded in the signer's
    | certificate are downloaded and checked before every signing operation.
    | Revoked certificates are rejected with CertificateRevokedException.
    |
    | Requires the `openssl` CLI binary in PATH.
    | Self-signed dev certificates have no CDP and are silently skipped.
    |
    | cache_ttl_hours: how long a downloaded CRL is cached (default 24 h).
    */
    'crl' => [
        'enabled'         => env('SIGNATURE_CRL_ENABLED', false),
        'cache_ttl_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Mode: standalone, hub or client
    |--------------------------------------------------------------------------
    | standalone  Today's behaviour: this app owns its signatures, devices and
    |             certificates. The default; nothing below applies.
    | hub         signature.uplb.edu.ph: everything standalone does, plus the
    |             hub API, sign requests, agent sign-in and the hub panels.
    | client      An app that uses the hub: no local signatures, devices or
    |             certificates; signing goes through the hub and the drag tray
    |             reads a read-only mirror of each person's image.
    |
    | See docs/hub/index.md.
    */
    'mode' => env('SIGNATURE_MODE', 'standalone'),

    'hub' => [
        // ── client mode ──────────────────────────────────────────────────
        'url'            => env('SIGNATURE_HUB_URL'),
        'client_id'      => env('SIGNATURE_HUB_CLIENT_ID'),
        'client_secret'  => env('SIGNATURE_HUB_CLIENT_SECRET'),
        'webhook_secret' => env('SIGNATURE_HUB_WEBHOOK_SECRET'),

        // Where mirrors are kept. Null = signature.storage_disk. 'rustfs' (an
        // s3 disk on rustfs.uplb.edu.ph) keeps images off this server.
        'mirror_disk'    => env('SIGNATURE_HUB_MIRROR_DISK'),
        // Folder for mirrors on a local disk; on RustFS the disk's own root
        // (the app's prefix) is used and this is ignored.
        'mirror_dir'     => 'signatures/hub',

        // Re-check a mirror's status when the viewer opens it and it is older
        // than this many seconds, in case a webhook was missed.
        'stale_after'    => (int) env('SIGNATURE_HUB_STALE_AFTER', 86400),

        // HTTP timeout and circuit breaker for calls to the hub.
        'timeout'        => (int) env('SIGNATURE_HUB_TIMEOUT', 10),
        'breaker'        => [
            'failures' => 3,     // consecutive failures that open the breaker
            'cooldown' => 60,    // seconds before trying again
        ],

        // Create a local user on first hub sign-in when no user matches by
        // hub link or email.
        'create_users'   => (bool) env('SIGNATURE_HUB_CREATE_USERS', true),

        // Send each routed document's version fingerprints and signers to
        // the hub as it changes, so the hub's verify page and Kukux Sign
        // Agent can verify its PDFs. Never the PDF itself. Backfill and catch
        // cancellations with `signature:hub-sync-documents`.
        'report_documents' => (bool) env('SIGNATURE_HUB_REPORT_DOCUMENTS', true),

        // Where "Change it at the hub" links point (person panel path).
        'profile_path'   => '/',

        // Webhook receiver: accepted clock skew, in seconds.
        'webhook_tolerance' => 300,

        // ── hub mode ─────────────────────────────────────────────────────
        // Master specimen images. Null = signature.storage_disk.
        'specimen_disk'  => env('SIGNATURE_HUB_SPECIMEN_DISK'),
        // Disk holding every app's mirror prefix, so the hub can delete a
        // revoked person's images itself (RustFS 'signature-mirrors').
        // Null = don't (rely on webhooks).
        'mirrors_disk'   => env('SIGNATURE_HUB_MIRRORS_DISK'),

        // Who people are: an Eloquent model fed from the HR Kafka topics.
        // Map its columns here, or bind Contracts\PersonnelDirectory yourself.
        'personnel' => [
            'model'   => env('SIGNATURE_HUB_PERSONNEL_MODEL'),
            'columns' => [
                'key'      => 'uuid',          // stable id; becomes the OIDC `sub`
                'emp_no'   => 'employee_number',
                'name'     => 'full_name',
                'email'    => 'email',
                'unit'     => 'unit_name',
                'position' => 'position_title',
                'active'   => 'is_active',
            ],
            'min_search'   => 3,   // characters before the identify form searches
            'max_results'  => 10,
            'search_quota' => 20,  // searches per provisional account
        ],

        // Sign-in, pairing and verification.
        'login_ttl'          => 120,     // seconds a sign-in challenge lives
        'require_verification' => true,  // D9: admin verifies each claim
        'block_days'         => 30,      // how long a rejected computer is refused
        'super_admin_role'   => 'super_admin',
        'admin_path'         => '/admin',
        'pair_rate_limit'    => 10,      // "Pair this computer" per IP per hour
        'transfer_ttl'       => 86400,   // seconds the old computer has to approve a move

        // Break-glass sign-in to the admin panel only (D10): email + password
        // + TOTP, from allowlisted IPs, every use audited and alerted. At most
        // two people: 'users' => ['admin@uplb.edu.ph' => '<base32 TOTP secret>'].
        'break_glass' => [
            'enabled' => (bool) env('SIGNATURE_HUB_BREAK_GLASS', false),
            'users'   => [],
            'ips'     => array_values(array_filter(array_map('trim', explode(',', (string) env('SIGNATURE_HUB_BREAK_GLASS_IPS', ''))))),
        ],

        // OAuth for apps (authorization code + PKCE, and client credentials).
        'token_ttl'      => 3600,
        'code_ttl'       => 60,

        // Webhooks to apps: retries back off from 1 minute up to 24 hours.
        'webhook_max_attempts' => 12,

        // Sign requests the agent must approve within this many seconds.
        'sign_request_ttl' => 300,

        // Agent download links on the landing page.
        'downloads' => [
            'mac'     => env('SIGNATURE_HUB_AGENT_MAC_URL'),
            'windows' => env('SIGNATURE_HUB_AGENT_WINDOWS_URL'),
        ],

        // Web sessions tied to the paired computer (docs/hub/sessions.md).
        // Unpairing the computer, "Sign out everywhere" in the agent, an
        // admin release, separation and a transfer end them, here and in
        // every app.
        'sessions' => [
            'idle'        => (int) env('SIGNATURE_HUB_SESSION_IDLE', 7200),      // seconds without a request
            'absolute'    => (int) env('SIGNATURE_HUB_SESSION_ABSOLUTE', 43200), // seconds at most, however active
            'handoff_ttl' => 60,     // seconds an "Open in browser" link from the agent lives
            // Refuse an "Open in browser" link opened from another network
            // than the agent's request (/24, /48). Off: allow and audit it.
            'handoff_same_network' => (bool) env('SIGNATURE_HUB_HANDOFF_SAME_NETWORK', true),
            // The private channel each user's open tabs listen on, for
            // "your session ended". {id} is the user's id.
            'user_channel' => env('SIGNATURE_HUB_USER_CHANNEL', 'App.Models.User.{id}'),
            // Where the desktop agent reaches Reverb (or Pusher) for live
            // updates of its session list. Empty: the broadcasting
            // connection's own host, port and scheme. Set these when that
            // host is internal (Reverb's server address), e.g. to the
            // VITE_REVERB_* values browsers use.
            'live_updates' => [
                'host'   => env('SIGNATURE_HUB_REVERB_HOST', env('VITE_REVERB_HOST')),
                'port'   => env('SIGNATURE_HUB_REVERB_PORT', env('VITE_REVERB_PORT')),
                'scheme' => env('SIGNATURE_HUB_REVERB_SCHEME', env('VITE_REVERB_SCHEME')),
            ],
        ],

        // Session, device and signature events for other apps (docs/hub/sessions.md).
        //   driver none   no outbox, no relay
        //   driver kafka  written to the outbox, published by
        //                 `php artisan signature:hub-relay` (needs
        //                 mateusjunges/laravel-kafka and its config/kafka.php)
        // Webhooks: also send session.ended / session.revoked to holder apps
        // over the existing signed webhooks, for apps without broker access.
        // webhooks_from (with driver kafka): `hub` writes webhooks as events
        // happen, as before; `kafka` leaves it to `signature:hub-webhook-feed`,
        // which reads the topics, so every event has one source (phase 4).
        'events' => [
            'driver'   => env('SIGNATURE_HUB_EVENTS_DRIVER', 'none'),
            'topics'   => [
                'session'   => env('SIGNATURE_HUB_TOPIC_SESSION', 'SIGNATURE_HUB.LIVE.session'),
                'device'    => env('SIGNATURE_HUB_TOPIC_DEVICE', 'SIGNATURE_HUB.LIVE.device'),
                'signature' => env('SIGNATURE_HUB_TOPIC_SIGNATURE', 'SIGNATURE_HUB.LIVE.signature'),
            ],
            'webhooks'      => (bool) env('SIGNATURE_HUB_SESSION_WEBHOOKS', true),
            'webhooks_from' => env('SIGNATURE_HUB_WEBHOOKS_FROM', 'hub'),
            'feed_group'    => env('SIGNATURE_HUB_WEBHOOK_FEED_GROUP', 'signature-hub-webhooks'),
            'batch'     => 100,  // outbox rows the relay sends per pass
            'keep_days' => 7,    // published rows are pruned after this many days
            'alert_after' => 120, // seconds the oldest unsent row may wait before `--check` fails
        ],

        // ── client mode: hub session events ──────────────────────────────
        // `php artisan signature:hub-consume` reads the hub's session topic
        // and ends this app's sessions that came from a hub session that
        // ended. The group id is this app's own (one per app, never shared).
        // With `signatures` on, it also reads the signature topic
        // (signature.updated / .revoked / .flagged, person.separated) in place
        // of those webhooks; ask the hub admin to mark the app as reading
        // Kafka (`signature:hub-app-delivery <app> kafka`) so they stop.
        'consumer' => [
            'group_id'        => env('SIGNATURE_HUB_CONSUMER_GROUP_ID'),
            'topic'           => env('SIGNATURE_HUB_TOPIC_SESSION', 'SIGNATURE_HUB.LIVE.session'),
            'signatures'      => (bool) env('SIGNATURE_HUB_CONSUME_SIGNATURES', false),
            'signature_topic' => env('SIGNATURE_HUB_TOPIC_SIGNATURE', 'SIGNATURE_HUB.LIVE.signature'),
        ],
    ],

];
