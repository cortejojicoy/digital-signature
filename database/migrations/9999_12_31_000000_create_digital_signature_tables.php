<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every table the package owns, in one migration.
 *
 * Up to v1.8.x the schema shipped as fifteen migrations. This file replaces
 * them, and must therefore work on two kinds of database:
 *
 *  - a fresh one, where it creates everything below; and
 *  - one that already ran the old migrations — auto-loaded or published, at
 *    any release — where those tables exist, possibly without the columns
 *    added in later releases.
 *
 * Hence every create is guarded by hasTable and every late column by
 * hasColumn: a host upgrading runs `php artisan migrate` and gets only what
 * it is missing. On such a database the old rows in the migrations table
 * still record who created the tables, so down() leaves them alone — rolling
 * back this migration must never drop signatures it did not create.
 *
 * Tables are created in dependency order: MySQL and Postgres require a
 * foreign key's target to exist at CREATE TABLE time, even though SQLite
 * would accept either order. `users` is the host app's own table.
 *
 * The 9999_12_31 prefix makes this sort after every real timestamp, so the
 * migrator always runs it after the host's own migrations — including a
 * `users` table created later than Laravel's default 0001_01_01 one. A future
 * package migration takes the next number (9999_12_31_000001, …). Publishing
 * replaces the prefix with the publish time, which also lands it last.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('digital_user_certificates')) {
            Schema::create('digital_user_certificates', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('pfx_path');                 // encrypted PFX on disk
                $t->string('fingerprint', 64)->unique(); // SHA-256 of cert DER
                $t->string('serial')->nullable();
                $t->string('subject_dn')->nullable();
                $t->string('driver', 32)->default('openssl');
                $t->timestamp('issued_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();

                $t->index('user_id');
            });
        }

        // The public halves of the keys a user signs from — the package's
        // `authorized_keys`. One row per key: a browser profile or a desktop
        // agent install. The private key never leaves the device.
        if (! Schema::hasTable('digital_signature_devices')) {
            Schema::create('digital_signature_devices', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();

                $t->string('label', 120);

                // SPKI, PEM-encoded. key_fingerprint is SHA-256 of the DER.
                $t->text('public_key');
                $t->string('key_fingerprint', 64);
                $t->string('algorithm', 16);                    // ES256 | RS256

                // browser — a Web Crypto key in one browser profile
                // agent   — a Secure Enclave / TPM key held by the desktop agent
                $t->string('kind', 16)->default('browser');
                $t->string('protection', 16)->default('browser'); // browser | software | tpm | secure_enclave
                $t->boolean('user_presence')->default(false);  // OS-enforced Touch ID / Hello on use
                $t->boolean('attested')->default(false);

                // Enums\DeviceType values; browser devices also write their
                // coarser desktop | mobile | tablet | unknown. detected_* is
                // what the agent reported, kept for audit and policy;
                // device_type may be the owner's correction of it.
                $t->string('device_type', 16)->default('unknown');
                $t->string('detected_device_type', 16)->nullable();
                $t->unsignedTinyInteger('chassis_type')->nullable();   // SMBIOS type 3 (Windows agents)
                $t->boolean('virtual')->default(false);                // firmware reported a VM
                $t->string('form_factor', 16)->nullable();          // laptop | desktop (agent only)
                $t->string('platform', 64)->nullable();
                $t->string('browser', 64)->nullable();
                $t->string('model', 120)->nullable();
                $t->text('user_agent')->nullable();

                // Agent only: salted hash of the hardware UUID, so a reinstall
                // can be recognised as the same machine; and the key the agent
                // signs its background API calls with.
                $t->string('hardware_id_hash', 64)->nullable();
                // hardware_id_hash while this is an active agent, else null.
                // Unique: one active pairing per computer for this app
                // (SigningDevice keeps it in step).
                $t->string('active_hardware_key', 64)->nullable()->unique('dsd_active_hardware_unique');
                // user_id while this is an active agent, else null. Unique:
                // one paired computer per account for this app.
                $t->unsignedBigInteger('active_agent_user_key')->nullable()->unique('dsd_active_agent_user_unique');
                $t->string('agent_version', 32)->nullable();
                $t->text('session_public_key')->nullable();
                $t->timestamp('rebound_at')->nullable();   // re-paired from the same computer

                // Agent only: where the identity key came from. platform — made
                // in the Secure Enclave / TPM; pkcs12 — imported from a
                // certificate file (PNPKI), whose chain was checked against
                // signature.devices.pkcs12 at pairing. The chain is public.
                $t->string('key_source', 16)->default('platform');
                $t->string('certificate_fingerprint', 64)->nullable();   // SHA-256 of the leaf DER, hex
                $t->string('certificate_serial', 128)->nullable();       // hex
                $t->text('certificate_issuer')->nullable();              // RFC 4514 DN
                $t->text('certificate_subject')->nullable();
                $t->timestamp('certificate_not_after')->nullable();
                $t->text('certificate_chain')->nullable();               // json: base64 DER, leaf first
                $t->timestamp('certificate_checked_at')->nullable();     // last definite revocation answer
                $t->string('certificate_status', 16)->nullable();        // good | revoked | unknown
                // How each use is approved: os — Touch ID / Windows Hello;
                // certificate_password — the certificate's own password.
                $t->string('presence_method', 32)->default('os');

                $t->string('status', 16)->default('active');   // active | pending | revoked

                $t->string('registered_ip', 45)->nullable();
                $t->string('last_used_ip', 45)->nullable();
                $t->timestamp('last_used_at')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();

                $t->unique(['user_id', 'key_fingerprint'], 'dsd_user_key_unique');
                $t->index(['user_id', 'status']);
                $t->index('hardware_id_hash');
                $t->index('certificate_fingerprint', 'dsd_certificate_fingerprint_idx');
            });
        }

        // A signing session owns one document through N signatures. The key
        // column is `base_document_path`: the PDF is rendered ONCE when the
        // session opens and frozen there. Without that, every signatory would
        // sign a freshly-rendered PDF and orphan the stamps of everyone before
        // them.
        if (! Schema::hasTable('digital_signing_sessions')) {
            Schema::create('digital_signing_sessions', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();

                // The host-app record being signed (implements Signable).
                $t->morphs('signable');

                $t->string('template_key', 64);

                // Rendered once at session open; never re-rendered.
                $t->string('base_document_path');
                $t->string('base_document_hash', 64)->nullable();

                // Advances with each signature; equals base_document_path until
                // the first signatory signs.
                $t->string('current_document_path')->nullable();
                $t->string('current_document_hash', 64)->nullable();

                // open | complete | cancelled | expired
                $t->string('status', 16)->default('open');

                // sequential | parallel — sequential honours SlotDefinition::$order.
                $t->string('sequence_mode', 16)->default('sequential');

                // progressive | incremental — see config('signature.multi_signature.mode').
                $t->string('signing_mode', 16)->default('progressive');

                $t->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();

                $t->timestamp('completed_at')->nullable();
                $t->timestamp('cancelled_at')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->timestamps();

                $t->index(['signable_type', 'signable_id', 'status'], 'dss_signable_status_idx');
                $t->index(['template_key', 'status']);
            });
        }

        if (! Schema::hasTable('digital_signatures')) {
            Schema::create('digital_signatures', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->nullable()->unique();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();

                // Polymorphic: any model that implements Signable
                $t->nullableMorphs('signable');

                // ── Multi-signatory chain ────────────────────────────────────
                // Set when this signature was produced as part of a signing
                // session. `sequence` + `parent_signature_id` make the chain
                // explicit: signature N's `document_hash` equals signature
                // N-1's `signed_document_hash`, so the whole progression is
                // verifiable from the database even where the PDF itself can
                // only carry the most recent PKCS#7 block.
                $t->foreignId('signing_session_id')
                    ->nullable()
                    ->constrained('digital_signing_sessions')
                    ->nullOnDelete();
                $t->string('slot_key', 64)->nullable();
                $t->unsignedSmallInteger('sequence')->nullable();
                $t->foreignId('parent_signature_id')
                    ->nullable()
                    ->constrained('digital_signatures')
                    ->nullOnDelete();

                $t->string('image_path');               // raw PNG stored on disk
                $t->string('document_hash', 64)->nullable();
                $t->string('image_hash', 64);           // SHA-256 of raw image bytes
                $t->string('signed_document_path')->nullable(); // final PDF path
                $t->string('signed_document_hash', 64)->nullable();
                $t->string('machine_fingerprint', 64)->nullable();

                // On a primary signature, the device it was created on; on a
                // document-signing row, the device it was used on. Null means
                // no verified device was present — delegated signing, a queue
                // worker, or an install that does not require one.
                $t->foreignId('device_id')
                    ->nullable()
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();

                // draw | upload | auto — `auto` marks a signature applied under
                // a delegation, with its owner absent from the request.
                $t->string('source', 16)->default('draw');
                $t->string('status', 16)->default('pending'); // pending | active | signed | revoked | failed

                $t->string('certificate_fingerprint', 64)->nullable();
                $t->text('certificate_password')->nullable();
                $t->text('pades_info')->nullable();     // JSON: TSA url, subfilter, reason

                $t->timestamp('signed_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();

                $t->index(['user_id', 'status']);
                $t->index('image_hash');
                $t->index(['signing_session_id', 'sequence'], 'ds_session_sequence_idx');
            });
        }

        if (! Schema::hasTable('signature_positions')) {
            Schema::create('signature_positions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('signature_id')->constrained('digital_signatures')->cascadeOnDelete();

                $t->unsignedSmallInteger('page')->default(1);
                $t->float('x');       // points from left
                $t->float('y');       // points from bottom (PDF coordinate space)
                $t->float('width')->default(160);
                $t->float('height')->default(60);

                $t->string('label')->nullable(); // optional visible label under image

                // Which side of this stamp the provenance caption sits on:
                // bottom | top | left | right. Per placement rather than per
                // application, because a form dictates it and one document can
                // hold several kinds of signature line — a line with the
                // printed name already underneath has no room below and plenty
                // beside it, while one at the foot of a page has the opposite
                // problem. Null falls back to signature.caption.position.
                $t->string('caption_position', 10)->nullable();
                $t->timestamps();
            });
        }

        // One row per (session, slot) — the unit of work a signatory acts on.
        // This is what the signatory's inbox lists, what the SignatoryPanel
        // renders, and what records the decision (signed / declined).
        if (! Schema::hasTable('digital_signature_requests')) {
            Schema::create('digital_signature_requests', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();

                $t->foreignId('signing_session_id')
                    ->constrained('digital_signing_sessions')
                    ->cascadeOnDelete();

                $t->string('slot_key', 64);
                $t->string('role', 64);

                // The resolved signatory. Nullable because a session can be
                // opened before every role is filled — the row then sits in
                // the `unassigned` state until the record is updated.
                $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();

                // Set once the slot is actually signed.
                $t->foreignId('signature_id')
                    ->nullable()
                    ->constrained('digital_signatures')
                    ->nullOnDelete();

                $t->unsignedSmallInteger('sequence')->default(0);
                $t->boolean('required')->default(true);

                // Mirrors Kukux\DigitalSignature\Signatories\RouteState.
                $t->string('state', 32)->default('unassigned');

                // Frozen placement in PDF points, captured when the request was
                // created so a later designer edit can't silently move a
                // signature that has already been agreed to.
                $t->unsignedSmallInteger('page')->nullable();
                $t->float('x')->nullable();
                $t->float('y')->nullable();
                $t->float('width')->nullable();
                $t->float('height')->nullable();

                $t->timestamp('requested_at')->nullable();
                $t->timestamp('responded_at')->nullable();
                $t->text('declined_reason')->nullable();

                $t->timestamps();

                $t->unique(['signing_session_id', 'slot_key'], 'dsr_session_slot_unique');
                $t->index(['user_id', 'state']);
            });
        }

        // A user's standing consent for their signature to be applied without
        // them being present in the request. Scoped deliberately narrowly — a
        // grant authorises ONE role on ONE template, expires, and can cap the
        // number of uses. It may only be created in the grantor's own
        // authenticated session; see SignatureDelegation::assertGrantable().
        if (! Schema::hasTable('digital_signature_delegations')) {
            Schema::create('digital_signature_delegations', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();

                // The grantor — the person whose signature may be auto-applied.
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();

                // The signature image the grant authorises. Revoking that
                // signature revokes the grant with it.
                $t->foreignId('signature_id')
                    ->constrained('digital_signatures')
                    ->cascadeOnDelete();

                $t->string('template_key', 64);

                // Null = every role on that template.
                $t->string('role', 64)->nullable();

                // Optional narrowing to one specific record.
                $t->nullableMorphs('signable');

                $t->unsignedInteger('max_uses')->nullable();
                $t->unsignedInteger('uses')->default(0);

                $t->timestamp('expires_at')->nullable();
                $t->timestamp('revoked_at')->nullable();

                // Provenance of the grant itself, for the audit trail.
                $t->string('granted_ip', 45)->nullable();
                $t->text('granted_user_agent')->nullable();

                $t->timestamps();

                $t->index(['user_id', 'template_key', 'role'], 'dsd_user_scope_idx');
            });
        }

        // Append-only record of every consequential act in the signing
        // pipeline. The non-negotiable case is auto-affix: a signature was
        // applied while its owner was not in the request, so the system must
        // be able to say exactly who was signed for, what triggered it, and
        // which grant authorised it.
        if (! Schema::hasTable('digital_signature_audits')) {
            Schema::create('digital_signature_audits', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();

                // session.opened, request.signed, request.declined,
                // signature.auto_affixed, delegation.granted, delegation.revoked, …
                $t->string('event', 64);

                // Whose signature the event concerns.
                $t->foreignId('subject_user_id')->nullable()->constrained('users')->nullOnDelete();

                // Who/what caused it. Null for scheduled or system-triggered acts.
                $t->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $t->string('actor_type', 32)->default('user'); // user | system | console | job

                $t->foreignId('signing_session_id')
                    ->nullable()
                    ->constrained('digital_signing_sessions')
                    ->nullOnDelete();

                $t->foreignId('signature_request_id')
                    ->nullable()
                    ->constrained('digital_signature_requests')
                    ->nullOnDelete();

                $t->foreignId('signature_id')
                    ->nullable()
                    ->constrained('digital_signatures')
                    ->nullOnDelete();

                // The grant that authorised an auto-affix, when applicable.
                $t->foreignId('delegation_id')
                    ->nullable()
                    ->constrained('digital_signature_delegations')
                    ->nullOnDelete();

                // The registered device the act came from, when there was one.
                $t->foreignId('device_id')
                    ->nullable()
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();

                $t->string('ip', 45)->nullable();
                $t->text('user_agent')->nullable();
                $t->text('context')->nullable(); // JSON

                $t->timestamps();

                $t->index(['subject_user_id', 'event']);
                $t->index(['signing_session_id', 'event']);
            });
        }

        if (! Schema::hasTable('digital_pdf_template_slots')) {
            Schema::create('digital_pdf_template_slots', function (Blueprint $t) {
                $t->id();

                // Pairs with PdfTemplate::key() / SlotDefinition::$key in code.
                // These are app-defined strings, not foreign keys — the table
                // only stores the saved coordinates; the template/slot
                // identity lives in code.
                $t->string('template_key', 64);
                $t->string('slot_key', 64);

                $t->unsignedSmallInteger('page')->default(1);
                $t->float('x');       // PDF points from left
                $t->float('y');       // PDF points from BOTTOM
                $t->float('width');
                $t->float('height');

                $t->timestamps();

                $t->unique(['template_key', 'slot_key']);
            });
        }

        // One desktop-agent pairing attempt: started on the web, claimed by
        // the agent with its keys, confirmed on the web, then exchanged once
        // for a token. See digital-signature-agent/docs/protocol.md "Pairing".
        if (! Schema::hasTable('digital_signature_agent_pairings')) {
            Schema::create('digital_signature_agent_pairings', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();

                // Only hashes: the code and the poll secret are bearer secrets.
                $t->string('user_code_hash', 64)->index();
                $t->string('nonce', 64);
                $t->string('poll_secret_hash', 64)->nullable();

                // pending | awaiting_confirmation | confirmed | rejected | expired
                $t->string('status', 24)->default('pending');

                // What the agent sent in its claim: keys, device description, attestation.
                $t->text('claim')->nullable();

                $t->foreignId('device_id')
                    ->nullable()
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();

                // The same user's device on the same computer, which
                // confirming updates in place instead of adding a device.
                $t->foreignId('replaces_device_id')
                    ->nullable()
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();

                $t->timestamp('token_issued_at')->nullable();
                $t->timestamp('expires_at');
                $t->timestamps();

                $t->index(['user_id', 'status']);
            });
        }

        // Bearer tokens for paired agents, one device each. Stored as SHA-256
        // only. A token alone is not enough to call the API: every request
        // also carries a proof signed by the device's session key
        // (AuthenticateAgent).
        if (! Schema::hasTable('digital_signature_agent_tokens')) {
            Schema::create('digital_signature_agent_tokens', function (Blueprint $t) {
                $t->id();
                $t->foreignId('device_id')
                    ->constrained('digital_signature_devices')
                    ->cascadeOnDelete();
                $t->string('token_hash', 64)->unique();
                $t->timestamp('last_used_at')->nullable();
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();
            });
        }

        // "Approve this signing on your computer": one request to a paired
        // agent to sign a receipt over a document hash. A completed job is
        // consumed by the signature it approved, which then records the agent
        // as its device. See digital-signature-agent/docs/protocol.md
        // "Signing jobs".
        if (! Schema::hasTable('digital_signature_agent_jobs')) {
            Schema::create('digital_signature_agent_jobs', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();

                // Which agent claimed it. Null until claimed.
                $t->foreignId('device_id')
                    ->nullable()
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();

                // The signature this approval was spent on.
                $t->foreignId('signature_id')
                    ->nullable()
                    ->constrained('digital_signatures')
                    ->nullOnDelete();

                $t->string('purpose', 32)->default('sign_receipt');
                $t->string('title');
                $t->nullableMorphs('signable');
                $t->string('payload_hash', 64);
                $t->string('nonce', 64);

                // Single use: cleared when the agent claims the job.
                $t->string('link_token_hash', 64)->nullable();

                // pending | claimed | completed | rejected | expired
                $t->string('status', 16)->default('pending');
                $t->string('reason', 32)->nullable();

                $t->timestamp('claimed_at')->nullable();
                $t->timestamp('completed_at')->nullable();
                $t->timestamp('consumed_at')->nullable();
                $t->timestamp('expires_at');
                $t->timestamps();

                $t->index(['user_id', 'status', 'payload_hash'], 'dsaj_user_status_payload_idx');
            });
        }

        // UPLB ID cards bound to an account (rfid-uplb-binding-plan). Only
        // HMAC(pepper, card digest) is kept: never the UID, nor the digest
        // the agent sends. Unique across every row, revoked ones included,
        // so a card belongs to one account. A user's active card is the row
        // with no revoked_at; binding the same card again reactivates it.
        if (! Schema::hasTable('digital_signature_rfid_cards')) {
            Schema::create('digital_signature_rfid_cards', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->char('digest_hmac', 64)->unique();
                $t->string('hint', 4);                  // "63F2": first 4 hex of the digest
                $t->string('card_type', 32)->default('unknown');
                $t->string('transport', 16);            // pcsc | hid_wedge

                // The paired computer it was tapped on.
                $t->foreignId('device_id')
                    ->nullable()
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();

                // self | in_person | registry
                $t->string('assurance', 16)->default('self');
                $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('verified_at')->nullable();
                $t->timestamp('bound_at')->nullable();  // last bound: on insert, and on reactivation
                $t->timestamp('revoked_at')->nullable();
                $t->string('revoked_reason', 32)->nullable();   // lost | replaced | admin
                $t->timestamps();

                $t->index(['user_id', 'revoked_at'], 'dsrc_user_revoked_idx');
            });
        }

        // Per-user choices that are the user's to make rather than the host
        // app's — today, where their floating launcher sits. One row per user,
        // created the first time they change something; absent means "use
        // the package config".
        if (! Schema::hasTable('digital_signature_user_preferences')) {
            Schema::create('digital_signature_user_preferences', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $t->text('preferences')->nullable();
                $t->timestamps();
            });
        }

        // Who may use each gated feature (Support\FeatureAccess), as set by a
        // super_admin from the launcher's Settings tab. One row per feature;
        // absent means everyone, so an app that never touches it is unchanged.
        if (! Schema::hasTable('digital_signature_feature_access')) {
            Schema::create('digital_signature_feature_access', function (Blueprint $t) {
                $t->id();
                $t->string('feature', 64)->unique();
                $t->string('mode', 16)->default('everyone');
                $t->text('user_ids')->nullable();
                $t->unsignedBigInteger('updated_by')->nullable();
                $t->timestamps();
            });
        }

        // ── Hub and client mode (docs/hub/index.md) ─────────────────────
        // Created in every mode, so switching an app between standalone and
        // client never needs a migration. Standalone never writes to them.

        // ── Hub: who a paired account is ─────────────────────────────────
        // One row per hub account. A provisional account (created by "Pair
        // this computer") is `unidentified` until its owner picks their
        // personnel record; `personnel_key` is the OIDC `sub` apps see.
        if (! Schema::hasTable('digital_signature_identities')) {
            Schema::create('digital_signature_identities', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $t->string('personnel_key', 64)->nullable();
                // unidentified | pending_verification | verified | rejected | retired | separated
                $t->string('status', 24)->default('unidentified');
                // Hash of the browser session that started the pairing: only
                // that browser may confirm it and sign in as the account.
                $t->string('session_hash', 64)->nullable();
                $t->unsignedSmallInteger('search_count')->default(0);
                $t->timestamp('claimed_at')->nullable();
                $t->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('verified_at')->nullable();
                $t->string('retired_reason', 64)->nullable();
                $t->timestamps();

                $t->index(['personnel_key', 'status']);
                $t->index('status');
            });
        }

        // A move of a person's signature to a new computer (account).
        if (! Schema::hasTable('digital_signature_transfers')) {
            Schema::create('digital_signature_transfers', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->string('personnel_key', 64);
                $t->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
                $t->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
                // The agent job sent to the old computer, when it is still around.
                $t->foreignId('agent_job_id')->nullable()->constrained('digital_signature_agent_jobs')->nullOnDelete();
                // pending | approved | rejected | expired
                $t->string('status', 16)->default('pending');
                $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();

                $t->index(['personnel_key', 'status']);
            });
        }

        // Computers refused after a rejected claim (R8), by hardware id hash.
        if (! Schema::hasTable('digital_signature_hub_blocks')) {
            Schema::create('digital_signature_hub_blocks', function (Blueprint $t) {
                $t->id();
                $t->string('hardware_id_hash', 64)->index();
                $t->string('reason', 64);
                $t->timestamp('until');
                $t->timestamps();
            });
        }

        // "Sign in with your computer": a usernameless challenge the agent
        // claims, bound to the browser session that asked.
        if (! Schema::hasTable('digital_signature_hub_logins')) {
            Schema::create('digital_signature_hub_logins', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->string('session_hash', 64);
                $t->string('match_code', 8);
                $t->string('link_token_hash', 64)->nullable();
                // Set when an agent claims it: whose computer answered.
                $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
                $t->foreignId('agent_job_id')->nullable()->constrained('digital_signature_agent_jobs')->nullOnDelete();
                // pending | claimed | approved | rejected | expired | consumed
                $t->string('status', 16)->default('pending');
                $t->string('ip', 45)->nullable();
                $t->text('user_agent')->nullable();
                $t->timestamp('expires_at');
                $t->timestamp('approved_at')->nullable();
                $t->timestamp('consumed_at')->nullable();
                $t->timestamps();
            });
        }

        // ── Hub: apps that use it ────────────────────────────────────────
        if (! Schema::hasTable('digital_signature_hub_apps')) {
            Schema::create('digital_signature_hub_apps', function (Blueprint $t) {
                $t->id();
                $t->string('client_id', 64)->unique();      // e.g. "performance"
                $t->string('name');
                $t->string('secret_hash', 64);
                $t->text('webhook_url')->nullable();
                $t->text('webhook_secret')->nullable();       // encrypted
                $t->text('redirect_uris')->nullable();        // JSON array
                $t->text('scopes')->nullable();               // JSON array
                // Prefix of this app's mirrors on the shared mirrors disk.
                $t->string('mirror_prefix', 64)->nullable();
                $t->boolean('active')->default(true);
                $t->timestamps();
            });
        }

        // Access tokens (client credentials, or a person via authorization code).
        if (! Schema::hasTable('digital_signature_hub_tokens')) {
            Schema::create('digital_signature_hub_tokens', function (Blueprint $t) {
                $t->id();
                $t->string('token_hash', 64)->unique();
                $t->foreignId('app_id')->constrained('digital_signature_hub_apps')->cascadeOnDelete();
                $t->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
                $t->text('scopes')->nullable();
                $t->timestamp('expires_at');
                $t->timestamp('revoked_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('digital_signature_hub_codes')) {
            Schema::create('digital_signature_hub_codes', function (Blueprint $t) {
                $t->id();
                $t->string('code_hash', 64)->unique();
                $t->foreignId('app_id')->constrained('digital_signature_hub_apps')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->text('redirect_uri');
                $t->string('code_challenge', 128);
                $t->timestamp('expires_at');
                $t->timestamp('used_at')->nullable();
                $t->timestamps();
            });
        }

        // Which apps hold a mirror of whose signature: webhooks go only to
        // them, and the image endpoint serves only them (least data).
        if (! Schema::hasTable('digital_signature_hub_holders')) {
            Schema::create('digital_signature_hub_holders', function (Blueprint $t) {
                $t->id();
                $t->foreignId('app_id')->constrained('digital_signature_hub_apps')->cascadeOnDelete();
                $t->string('personnel_key', 64);
                $t->timestamp('linked_at')->nullable();      // signed in / named
                $t->timestamp('last_pulled_at')->nullable();
                $t->timestamps();

                $t->unique(['app_id', 'personnel_key']);
            });
        }

        // A hash an app asked the hub to sign.
        if (! Schema::hasTable('digital_signature_hub_sign_requests')) {
            Schema::create('digital_signature_hub_sign_requests', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->foreignId('app_id')->constrained('digital_signature_hub_apps')->cascadeOnDelete();
                $t->string('personnel_key', 64);
                $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $t->foreignId('signature_id')->nullable()->constrained('digital_signatures')->nullOnDelete();
                $t->foreignId('agent_job_id')->nullable()->constrained('digital_signature_agent_jobs')->nullOnDelete();
                $t->string('idempotency_key', 128)->nullable();
                $t->string('document_hash', 64);
                $t->string('specimen_hash', 64);
                $t->string('title');
                $t->string('slot', 128)->nullable();
                $t->string('capacity')->nullable();
                // pending | approved | signed | declined | refused | expired | failed
                $t->string('status', 16)->default('pending');
                $t->string('refusal_reason', 64)->nullable();
                $t->longText('cms')->nullable();               // base64 DER
                $t->string('certificate_fingerprint', 64)->nullable();
                $t->timestamp('signed_at')->nullable();
                $t->timestamp('expires_at');
                $t->timestamps();

                $t->unique(['app_id', 'idempotency_key'], 'dshsr_app_idempotency_unique');
                $t->index(['personnel_key', 'status']);
            });
        }

        // Outbox: every webhook is written here first, then delivered.
        if (! Schema::hasTable('digital_signature_hub_webhooks')) {
            Schema::create('digital_signature_hub_webhooks', function (Blueprint $t) {
                $t->id();
                $t->uuid('uuid')->unique();
                $t->foreignId('app_id')->constrained('digital_signature_hub_apps')->cascadeOnDelete();
                $t->string('event', 64);
                $t->longText('payload');                        // JSON
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->timestamp('next_attempt_at')->nullable();
                $t->timestamp('delivered_at')->nullable();
                $t->unsignedSmallInteger('last_status')->nullable();
                $t->text('last_error')->nullable();
                $t->timestamps();

                $t->index(['delivered_at', 'next_attempt_at'], 'dshw_delivery_due_idx');
                $t->index(['app_id', 'delivered_at']);
            });
        }

        // ── Client: this app's link to the hub ───────────────────────────
        // A local user ↔ hub person. A package table so client mode never
        // alters the host's users table (decision D8).
        if (! Schema::hasTable('digital_signature_hub_accounts')) {
            Schema::create('digital_signature_hub_accounts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
                $t->string('sub', 64)->unique();
                $t->text('claims')->nullable();                 // JSON: name, emp_no, unit…
                $t->timestamp('linked_at')->nullable();
                $t->timestamps();
            });
        }

        // A signature this app is waiting on the hub for.
        if (! Schema::hasTable('digital_signature_hub_pending_signs')) {
            Schema::create('digital_signature_hub_pending_signs', function (Blueprint $t) {
                $t->id();
                $t->uuid('hub_request_id')->nullable()->unique();
                $t->string('agent_job_uuid', 36)->nullable()->index();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->foreignId('signature_request_id')->nullable()->constrained('digital_signature_requests')->nullOnDelete();
                $t->string('idempotency_key', 64)->unique();
                $t->string('document_hash', 64);               // digest sent to the hub
                $t->string('source_hash', 64)->nullable();     // the document before stamping
                $t->string('specimen_hash', 64);
                $t->string('prepared_path')->nullable();       // stamped PDF with placeholder
                $t->text('payload')->nullable();               // JSON: title, slot, capacity…
                // pending | approved | signed | declined | refused | expired | failed | unsent | done
                $t->string('status', 16)->default('unsent');
                $t->string('reason', 64)->nullable();
                $t->longText('cms')->nullable();
                $t->unsignedSmallInteger('attempts')->default(0);
                $t->timestamps();

                $t->index(['user_id', 'status']);
                $t->index(['user_id', 'source_hash']);
            });
        }

        // Webhook ids already handled (dedupe).
        if (! Schema::hasTable('digital_signature_hub_events')) {
            Schema::create('digital_signature_hub_events', function (Blueprint $t) {
                $t->id();
                $t->string('event_id', 64)->unique();
                $t->string('event', 64);
                $t->timestamp('received_at');
            });
        }

        // A document an app routed, as it reported it to the hub, so the
        // hub can verify a PDF it never held. `report` is a
        // Verification\DocumentSnapshot array: title, status, slots.
        if (! Schema::hasTable('digital_signature_hub_documents')) {
            Schema::create('digital_signature_hub_documents', function (Blueprint $t) {
                $t->id();
                $t->foreignId('app_id')->constrained('digital_signature_hub_apps')->cascadeOnDelete();
                $t->uuid('uuid');                       // the app's signing session uuid
                $t->string('title')->nullable();
                $t->string('status', 16);               // open | complete | cancelled | expired
                $t->json('report');
                $t->timestamp('reported_at');
                $t->timestamps();

                $t->unique(['app_id', 'uuid'], 'dshd_app_uuid_unique');
            });
        }

        // One row per version of a reported document: what a lookup finds by.
        if (! Schema::hasTable('digital_signature_hub_document_versions')) {
            Schema::create('digital_signature_hub_document_versions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('document_id')->constrained('digital_signature_hub_documents')->cascadeOnDelete();
                $t->unsignedInteger('number');          // 0 = the frozen base
                $t->char('sha256', 64)->index();
                $t->timestamps();

                $t->unique(['document_id', 'number'], 'dshdv_document_number_unique');
            });
        }

        // Device-bound sessions (docs/hub/sessions.md). Hub: one row per web
        // session, tied to the computer that created it.
        if (! Schema::hasTable('digital_signature_hub_sessions')) {
            Schema::create('digital_signature_hub_sessions', function (Blueprint $t) {
                $t->id();
                $t->string('sid', 40)->unique();           // hs_ + ULID: an identifier, not a secret
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('personnel_key')->nullable();   // the OIDC sub, once identified
                $t->foreignId('device_id')->nullable()
                    ->constrained('digital_signature_devices')->nullOnDelete();
                $t->string('created_via', 20);             // pairing | agent_open | agent_login
                // The Laravel session id, encrypted: what revoking deletes from
                // the session store. Kept current by EnsureHubSessionActive.
                $t->text('session_id')->nullable();
                $t->string('browser', 120)->nullable();
                $t->string('ip', 45)->nullable();
                $t->timestamp('last_seen_at')->nullable();
                $t->timestamp('expires_at');
                $t->timestamp('ended_at')->nullable();
                $t->string('end_reason', 30)->nullable();
                $t->timestamps();

                $t->index(['device_id', 'ended_at']);
                $t->index(['user_id', 'ended_at']);
            });
        }

        // Hub: "Open in browser" links from the desktop app. Single use,
        // short-lived, stored only as a hash.
        if (! Schema::hasTable('digital_signature_hub_handoffs')) {
            Schema::create('digital_signature_hub_handoffs', function (Blueprint $t) {
                $t->id();
                $t->string('code_hash', 64)->unique();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->foreignId('device_id')->constrained('digital_signature_devices')->cascadeOnDelete();
                $t->foreignId('agent_job_id')->nullable()
                    ->constrained('digital_signature_agent_jobs')->nullOnDelete();
                $t->string('agent_ip', 45)->nullable();
                $t->timestamp('expires_at');
                $t->timestamp('used_at')->nullable();
                $t->timestamps();
            });
        }

        // Hub: events waiting for the relay (signature:hub-relay). Written in
        // the same transaction as the change, so a crash delays an event but
        // never loses it.
        if (! Schema::hasTable('digital_signature_hub_outbox')) {
            Schema::create('digital_signature_hub_outbox', function (Blueprint $t) {
                $t->id();
                $t->string('event_id', 40)->unique();
                $t->string('topic', 191);
                $t->string('message_key', 191);
                $t->string('type', 64);
                $t->json('payload');
                $t->unsignedInteger('attempts')->default(0);
                $t->text('last_error')->nullable();
                $t->timestamp('published_at')->nullable()->index();
                $t->timestamps();
            });
        }

        // Client: which of this app's sessions came from which hub session,
        // so a hub sign-out ends exactly those.
        if (! Schema::hasTable('digital_signature_hub_client_sessions')) {
            Schema::create('digital_signature_hub_client_sessions', function (Blueprint $t) {
                $t->id();
                $t->string('sid', 40)->index();
                $t->string('sub')->nullable();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('device_uuid', 64)->nullable();
                $t->text('session_id')->nullable();        // encrypted, like the hub's
                $t->timestamp('ended_at')->nullable();
                $t->string('end_reason', 30)->nullable();
                $t->timestamps();
            });
        }

        $this->addColumnsMissingFromEarlierReleases();

        // Primary (reusable) signatures — those with no signable_id — were
        // once persisted as status='pending'; a registered signature image is
        // just "available for use". Only for databases the old backfill
        // migration never reached: rows written since are left as they are.
        if (! $this->legacyMigrationRan('backfill_primary_digital_signatures_active_status')) {
            DB::table('digital_signatures')
                ->whereNull('signable_id')
                ->where('status', 'pending')
                ->update(['status' => 'active']);
        }
    }

    public function down(): void
    {
        // These tables were created by the pre-consolidation migrations, and
        // may hold real signatures; this migration only adopted them.
        if ($this->legacyMigrationRan('create_digital_signatures_table')) {
            return;
        }

        // Device-bound sessions: they point at devices, users and jobs.
        Schema::dropIfExists('digital_signature_hub_client_sessions');
        Schema::dropIfExists('digital_signature_hub_outbox');
        Schema::dropIfExists('digital_signature_hub_handoffs');
        Schema::dropIfExists('digital_signature_hub_sessions');

        Schema::dropIfExists('digital_signature_hub_document_versions');
        Schema::dropIfExists('digital_signature_hub_documents');
        Schema::dropIfExists('digital_signature_hub_events');
        Schema::dropIfExists('digital_signature_hub_pending_signs');
        Schema::dropIfExists('digital_signature_hub_accounts');
        Schema::dropIfExists('digital_signature_hub_webhooks');
        Schema::dropIfExists('digital_signature_hub_sign_requests');
        Schema::dropIfExists('digital_signature_hub_holders');
        Schema::dropIfExists('digital_signature_hub_codes');
        Schema::dropIfExists('digital_signature_hub_tokens');
        Schema::dropIfExists('digital_signature_hub_apps');
        Schema::dropIfExists('digital_signature_hub_logins');
        Schema::dropIfExists('digital_signature_hub_blocks');
        Schema::dropIfExists('digital_signature_transfers');
        Schema::dropIfExists('digital_signature_identities');
        Schema::dropIfExists('digital_signature_feature_access');
        Schema::dropIfExists('digital_signature_user_preferences');
        Schema::dropIfExists('digital_signature_rfid_cards');
        Schema::dropIfExists('digital_signature_agent_jobs');
        Schema::dropIfExists('digital_signature_agent_tokens');
        Schema::dropIfExists('digital_signature_agent_pairings');
        Schema::dropIfExists('digital_pdf_template_slots');
        Schema::dropIfExists('digital_signature_audits');
        Schema::dropIfExists('digital_signature_delegations');
        Schema::dropIfExists('digital_signature_requests');
        Schema::dropIfExists('signature_positions');
        Schema::dropIfExists('digital_signatures');
        Schema::dropIfExists('digital_signing_sessions');
        Schema::dropIfExists('digital_signature_devices');
        Schema::dropIfExists('digital_user_certificates');
    }

    /**
     * Columns that later releases added to tables which had already shipped.
     * A fresh table above already has them; a table from an older release
     * does not.
     */
    protected function addColumnsMissingFromEarlierReleases(): void
    {
        // Hub / client mode. A mirror is a digital_signatures row with
        // source = 'hub'; the hub's master rows keep the RustFS version id.
        foreach ([
            'hub_uuid'       => fn (Blueprint $t) => $t->uuid('hub_uuid')->nullable()->index(),
            'hub_image_hash' => fn (Blueprint $t) => $t->string('hub_image_hash', 64)->nullable(),
            'hub_synced_at'  => fn (Blueprint $t) => $t->timestamp('hub_synced_at')->nullable(),
            'hub_version_id' => fn (Blueprint $t) => $t->string('hub_version_id', 128)->nullable(),
        ] as $column => $add) {
            if (! Schema::hasColumn('digital_signatures', $column)) {
                Schema::table('digital_signatures', $add);
            }
        }

        // The app reads the hub's Kafka topics itself: broadcast events
        // (session.*, signature.*, person.separated) are not also sent to it
        // as webhooks. sign_request.completed always is.
        if (! Schema::hasColumn('digital_signature_hub_apps', 'reads_kafka')) {
            Schema::table('digital_signature_hub_apps', function (Blueprint $t) {
                $t->boolean('reads_kafka')->default(false);
            });
        }

        // The hub session an authorization code was issued from, so the app
        // learns which hub session (and computer) its sign-in came from.
        if (! Schema::hasColumn('digital_signature_hub_codes', 'sid')) {
            Schema::table('digital_signature_hub_codes', function (Blueprint $t) {
                $t->string('sid', 40)->nullable();
            });
        }

        // Which app asked (shown by the agent), and what a purpose needs
        // (a login's match code, a transfer's new computer).
        if (! Schema::hasColumn('digital_signature_agent_jobs', 'requesting_app')) {
            Schema::table('digital_signature_agent_jobs', function (Blueprint $t) {
                $t->string('requesting_app', 128)->nullable();
            });
        }

        if (! Schema::hasColumn('digital_signature_agent_jobs', 'meta')) {
            Schema::table('digital_signature_agent_jobs', function (Blueprint $t) {
                $t->text('meta')->nullable();
            });
        }

        // The job needs a tap of a UPLB ID card (bind_card, or signing under
        // signature.devices.rfid.require_for_signing). A column rather than
        // meta, so nothing that rewrites meta can drop the requirement.
        if (! Schema::hasColumn('digital_signature_agent_jobs', 'rfid_required')) {
            Schema::table('digital_signature_agent_jobs', function (Blueprint $t) {
                $t->boolean('rfid_required')->default(false);
            });
        }

        // The hub's audit trail: which app, and which person across accounts.
        if (! Schema::hasColumn('digital_signature_audits', 'app')) {
            Schema::table('digital_signature_audits', function (Blueprint $t) {
                $t->string('app', 64)->nullable()->index();
            });
        }

        if (! Schema::hasColumn('digital_signature_audits', 'personnel_key')) {
            Schema::table('digital_signature_audits', function (Blueprint $t) {
                $t->string('personnel_key', 64)->nullable();
                $t->index(['personnel_key', 'created_at'], 'dsa_personnel_created_idx');
            });
        }

        if (! Schema::hasColumn('signature_positions', 'caption_position')) {
            Schema::table('signature_positions', function (Blueprint $t) {
                $t->string('caption_position', 10)->nullable()->after('label');
            });
        }

        if (! Schema::hasColumn('digital_signatures', 'device_id')) {
            Schema::table('digital_signatures', function (Blueprint $t) {
                $t->foreignId('device_id')
                    ->nullable()
                    ->after('machine_fingerprint')
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('digital_signature_audits', 'device_id')) {
            Schema::table('digital_signature_audits', function (Blueprint $t) {
                $t->foreignId('device_id')
                    ->nullable()
                    ->after('delegation_id')
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('digital_signature_devices', 'detected_device_type')) {
            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->string('detected_device_type', 16)->nullable()->after('device_type');
                $t->unsignedTinyInteger('chassis_type')->nullable()->after('detected_device_type');
                $t->boolean('virtual')->default(false)->after('chassis_type');
                $t->timestamp('rebound_at')->nullable()->after('session_public_key');
            });
        }

        if (! Schema::hasColumn('digital_signature_devices', 'active_hardware_key')) {
            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->string('active_hardware_key', 64)->nullable()->after('hardware_id_hash');
            });

            $this->backfillActiveHardwareKeys();

            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->unique('active_hardware_key', 'dsd_active_hardware_unique');
            });
        }

        if (! Schema::hasColumn('digital_signature_devices', 'active_agent_user_key')) {
            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->unsignedBigInteger('active_agent_user_key')->nullable()->after('active_hardware_key');
            });

            $this->backfillActiveAgentUserKeys();

            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->unique('active_agent_user_key', 'dsd_active_agent_user_unique');
            });
        }

        // Agents whose identity key is an imported certificate. Existing
        // devices are all platform keys, which the default says.
        if (! Schema::hasColumn('digital_signature_devices', 'key_source')) {
            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->string('key_source', 16)->default('platform')->after('rebound_at');
                $t->string('certificate_fingerprint', 64)->nullable()->after('key_source');
                $t->string('certificate_serial', 128)->nullable()->after('certificate_fingerprint');
                $t->text('certificate_issuer')->nullable()->after('certificate_serial');
                $t->text('certificate_subject')->nullable()->after('certificate_issuer');
                $t->timestamp('certificate_not_after')->nullable()->after('certificate_subject');
                $t->text('certificate_chain')->nullable()->after('certificate_not_after');
                $t->timestamp('certificate_checked_at')->nullable()->after('certificate_chain');
                $t->string('certificate_status', 16)->nullable()->after('certificate_checked_at');

                $t->index('certificate_fingerprint', 'dsd_certificate_fingerprint_idx');
            });
        }

        // Agents approved with the certificate's password instead of Touch
        // ID / Hello. Existing devices all used the OS, which the default says.
        if (! Schema::hasColumn('digital_signature_devices', 'presence_method')) {
            Schema::table('digital_signature_devices', function (Blueprint $t) {
                $t->string('presence_method', 32)->default('os')->after('certificate_status');
            });
        }

        if (! Schema::hasColumn('digital_signature_agent_pairings', 'replaces_device_id')) {
            Schema::table('digital_signature_agent_pairings', function (Blueprint $t) {
                $t->foreignId('replaces_device_id')
                    ->nullable()
                    ->after('device_id')
                    ->constrained('digital_signature_devices')
                    ->nullOnDelete();
            });
        }

        // 3.0.0 and 3.0.1 gave this table's unique index a generated name past
        // MySQL's 64-character limit. On MySQL and MariaDB the table was created,
        // that index failed, and the migration stopped before its other two
        // indexes, so a rerun skips the table without all three. Matched by
        // columns: PostgreSQL truncated the long name instead of failing.
        foreach ([
            [['uuid'], 'unique', fn (Blueprint $t) => $t->unique('uuid')],
            [['app_id', 'idempotency_key'], 'unique', fn (Blueprint $t) => $t->unique(['app_id', 'idempotency_key'], 'dshsr_app_idempotency_unique')],
            [['personnel_key', 'status'], null, fn (Blueprint $t) => $t->index(['personnel_key', 'status'])],
        ] as [$columns, $type, $add]) {
            if (! Schema::hasIndex('digital_signature_hub_sign_requests', $columns, $type)) {
                Schema::table('digital_signature_hub_sign_requests', $add);
            }
        }
    }

    /**
     * An install from before one-pairing-per-computer may already hold two
     * active agent devices for one computer. The newest keeps the key; the
     * rest stay active but unkeyed, so the unique index can be built and no
     * one loses a working device on upgrade. Pairing checks still see them.
     */
    protected function backfillActiveHardwareKeys(): void
    {
        DB::table('digital_signature_devices')
            ->where('kind', 'agent')
            ->where('status', 'active')
            ->whereNotNull('hardware_id_hash')
            ->orderByDesc('id')
            ->get(['id', 'hardware_id_hash'])
            ->unique('hardware_id_hash')
            ->each(fn (object $row) => DB::table('digital_signature_devices')
                ->where('id', $row->id)
                ->update(['active_hardware_key' => $row->hardware_id_hash]));
    }

    /**
     * An install from before one-computer-per-account may already hold
     * several active agent devices for one account. As with the hardware key,
     * the newest keeps the key and the rest stay active but unkeyed: no one
     * loses a working computer, and pairing checks refuse a new one until
     * the account is down to one.
     */
    protected function backfillActiveAgentUserKeys(): void
    {
        DB::table('digital_signature_devices')
            ->where('kind', 'agent')
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get(['id', 'user_id'])
            ->unique('user_id')
            ->each(fn (object $row) => DB::table('digital_signature_devices')
                ->where('id', $row->id)
                ->update(['active_agent_user_key' => $row->user_id]));
    }

    /**
     * Whether one of the pre-consolidation migrations is recorded as run,
     * under either its original name or a published copy's timestamp.
     */
    protected function legacyMigrationRan(string $suffix): bool
    {
        $repository = app('migration.repository');

        if (! $repository->repositoryExists()) {
            return false;
        }

        foreach ($repository->getRan() as $migration) {
            if (str_ends_with($migration, '_'.$suffix)) {
                return true;
            }
        }

        return false;
    }
};
