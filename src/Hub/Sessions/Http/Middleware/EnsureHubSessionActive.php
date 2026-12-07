<?php

namespace Kukux\DigitalSignature\Hub\Sessions\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Kukux\DigitalSignature\Hub\Identity\HubRedirector;
use Kukux\DigitalSignature\Hub\Sessions\HubSessions;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every hub web request (pushed onto the `web` group in hub mode): a browser
 * whose hub session ended (signed out elsewhere, computer unpaired, too long
 * idle) is signed out here, and sent to the landing page.
 *
 * A session without a sid predates device-bound sessions, or is a
 * break-glass session (which never came from a computer): left alone, and
 * it runs out at the session lifetime as before.
 */
class EnsureHubSessionActive
{
    public function __construct(private readonly HubSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! HubSessions::enabled()) {
            return $next($request);
        }

        $sid = $request->session()->get(HubSessions::SESSION_KEY);
        $user = $request->user();

        if (! is_string($sid)) {
            return $next($request);
        }

        if ($user !== null && $this->sessions->check($request->session(), $sid, (int) $user->getAuthIdentifier())) {
            return $next($request);
        }

        // Signed out of the hub, or a guest still carrying an ended sid.
        if ($user !== null) {
            Auth::guard()->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($user === null) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            return response()->json([
                'error'    => 'session_ended',
                'message'  => 'You were signed out. Sign in again with your computer.',
                'redirect' => app(HubRedirector::class)->landingUrl(),
            ], 401);
        }

        return redirect()->to(app(HubRedirector::class)->landingUrl());
    }
}
