<?php

namespace Kukux\DigitalSignature\Client\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Kukux\DigitalSignature\Client\HubClientSessions;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client mode, every web request: a session that came from a hub session
 * the hub has since ended (signed out, computer unpaired, separated) is
 * signed out here too. Sessions from the app's own login, which never came
 * from the hub, are left alone.
 */
class EnsureHubSessionLive
{
    public function __construct(private readonly HubClientSessions $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            return $next($request);
        }

        $sid = $request->session()->get(HubClientSessions::SESSION_KEY);

        if (! is_string($sid) || $this->sessions->check($request->session(), $sid)) {
            return $next($request);
        }

        $signedIn = Auth::check();

        if ($signedIn) {
            Auth::guard()->logout();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if (! $signedIn) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->hasHeader('X-Livewire')) {
            return response()->json(['error' => 'session_ended', 'message' => 'You were signed out of UPLB Signature. Sign in again.'], 401);
        }

        return redirect()->guest(url()->current());
    }
}
