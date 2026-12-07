<?php

namespace Kukux\DigitalSignature\Hub\Sessions\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Kukux\DigitalSignature\Hub\Identity\HubRedirector;
use Kukux\DigitalSignature\Hub\Identity\IdentityException;
use Kukux\DigitalSignature\Hub\Sessions\WebSessionHandoff;

/**
 * GET signature/hub/handoff/{code}: the link "Open in browser" in the agent
 * opens. Signs the browser in and moves on to a URL without the code. No
 * referrer and no caching, so the code never leaves this response.
 */
class HandoffController extends Controller
{
    private const HEADERS = [
        'Referrer-Policy' => 'no-referrer',
        'Cache-Control'   => 'no-store, private',
    ];

    public function __invoke(Request $request, string $code, WebSessionHandoff $handoff): RedirectResponse
    {
        try {
            $handoff->redeem($request->session(), $code, $request->ip(), $request->userAgent());
        } catch (IdentityException $e) {
            abort(403, $e->getMessage(), self::HEADERS);
        }

        return redirect()
            ->to(app(HubRedirector::class)->afterSignIn(Auth::user()), 303)
            ->withHeaders(self::HEADERS);
    }
}
