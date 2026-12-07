<?php

/*
 * Hub mode only (signature.mode = hub): pair-first onboarding, agent sign-in
 * and break-glass. Loaded by Hub\HubIdentityServiceProvider.
 * See docs/hub/identity.md.
 */

use Illuminate\Support\Facades\Route;
use Kukux\DigitalSignature\Hub\Identity\Http\Controllers\AgentLoginController;
use Kukux\DigitalSignature\Hub\Identity\Http\Controllers\BreakGlassController;
use Kukux\DigitalSignature\Hub\Identity\Http\Controllers\GuestPairingController;
use Kukux\DigitalSignature\Hub\Identity\Http\Controllers\HubLoginController;
use Kukux\DigitalSignature\Hub\Identity\Http\Controllers\LandingRedirectController;
use Kukux\DigitalSignature\Hub\Sessions\Http\Controllers\AgentSessionsController;
use Kukux\DigitalSignature\Hub\Sessions\Http\Controllers\HandoffController;
use Kukux\DigitalSignature\Http\Middleware\AuthenticateAgent;
use Kukux\DigitalSignature\Http\Middleware\EnsureAgentVersion;

// The browser: the landing page's scripts. `web` for the session that binds
// a pairing or a sign-in to this browser; the per-IP limit on starting a
// pairing (hub.pair_rate_limit) is GuestPairing's own.
Route::prefix('signature/hub')
    ->middleware(['web'])
    ->name('signature.hub.')
    ->group(function () {
        Route::middleware('throttle:120,1,signature-hub-web')->group(function () {
            Route::post('pairings', [GuestPairingController::class, 'store'])->name('pairings.store');
            Route::get('pairings/{uuid}', [GuestPairingController::class, 'show'])->whereUuid('uuid')->name('pairings.show');
            Route::post('pairings/{uuid}/confirm', [GuestPairingController::class, 'confirm'])->whereUuid('uuid')->name('pairings.confirm');
            Route::post('pairings/{uuid}/cancel', [GuestPairingController::class, 'cancel'])->whereUuid('uuid')->name('pairings.cancel');

            Route::post('login/challenges', [HubLoginController::class, 'store'])->middleware('throttle:20,1,signature-hub-login')->name('login.store');
            Route::get('login/challenges/{uuid}', [HubLoginController::class, 'show'])->whereUuid('uuid')->name('login.show');
        });

        // Where a guest is sent to sign in (OAuth authorize uses this name).
        Route::get('landing', LandingRedirectController::class)->name('landing');

        // "Open in browser" from the agent (docs/hub/sessions.md): single use.
        Route::get('handoff/{code}', HandoffController::class)
            ->where('code', '[A-Za-z0-9_-]{43,128}')
            ->middleware('throttle:30,1,signature-hub-handoff')
            ->name('handoff');

        Route::get('break-glass', [BreakGlassController::class, 'show'])->name('break-glass');
        Route::post('break-glass', [BreakGlassController::class, 'store'])->middleware('throttle:10,1,signature-hub-break-glass')->name('break-glass.store');
    });

// The agent: outside `web` (no cookies, no CSRF), authenticated like
// jobs/{job}/claim. Wire contract: docs/hub/contracts.md §4.
Route::prefix('signature/agent')
    ->middleware([EnsureAgentVersion::class, AuthenticateAgent::class, 'throttle:120,1,signature-hub-agent'])
    ->name('signature.agent.')
    ->group(function () {
        Route::post('logins/{challenge}/claim', [AgentLoginController::class, 'claim'])->whereUuid('challenge')->name('logins.claim');

        // Device-bound sessions (docs/hub/sessions.md, contracts.md §4.6).
        Route::post('web-sessions', [AgentSessionsController::class, 'open'])->name('web-sessions.open');
        Route::get('sessions', [AgentSessionsController::class, 'index'])->name('sessions.index');
        Route::delete('sessions', [AgentSessionsController::class, 'destroyAll'])->name('sessions.destroy-all');
        Route::delete('sessions/{sid}', [AgentSessionsController::class, 'destroy'])
            ->where('sid', 'hs_[0-9A-Za-z]{26}')->name('sessions.destroy');
        Route::post('broadcasting/auth', [AgentSessionsController::class, 'auth'])->name('broadcasting.auth');
    });
