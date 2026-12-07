<?php

namespace Kukux\DigitalSignature\Hub\Sessions\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Kukux\DigitalSignature\Agent\AgentApiException;
use Kukux\DigitalSignature\Hub\Sessions\HubSessions;
use Kukux\DigitalSignature\Hub\Sessions\HubSessionsChanged;
use Kukux\DigitalSignature\Hub\Sessions\WebSessionHandoff;
use Kukux\DigitalSignature\Http\Middleware\AuthenticateAgent;
use Kukux\DigitalSignature\Models\HubSession;
use Kukux\DigitalSignature\Models\SigningDevice;

/**
 * The agent's side of device-bound sessions (docs/hub/sessions.md,
 * docs/hub/contracts.md §4.6). Authenticated like every agent call: bearer
 * token plus a request proof by the session key.
 *
 *   POST   agent/web-sessions          a web_session job: "Open in browser"
 *   GET    agent/sessions              the browsers this computer signed in,
 *                                      and how to hear about changes live
 *   DELETE agent/sessions              Sign out everywhere
 *   DELETE agent/sessions/{sid}        sign out one browser
 *   POST   agent/broadcasting/auth     its own private channel, nothing else
 */
class AgentSessionsController extends Controller
{
    public function __construct(
        private readonly HubSessions $sessions,
        private readonly WebSessionHandoff $handoff,
    ) {}

    public function open(Request $request): JsonResponse
    {
        return response()->json($this->handoff->request($this->device($request)));
    }

    public function index(Request $request): JsonResponse
    {
        $device = $this->device($request);

        return response()->json([
            'sessions'     => $this->sessions->forDevice($device)->map(fn (HubSession $s) => [
                'sid'          => $s->sid,
                'browser'      => (string) $s->browser,
                'ip'           => (string) $s->ip,
                'created_via'  => $s->created_via,
                'created_at'   => $s->created_at?->toIso8601String(),
                'last_seen_at' => $s->last_seen_at?->toIso8601String(),
                'expires_at'   => $s->expires_at->toIso8601String(),
            ])->values()->all(),
            'live_updates' => $this->liveUpdates($device),
        ]);
    }

    public function destroyAll(Request $request): JsonResponse
    {
        return response()->json(['ended' => $this->sessions->revokeForAgent($this->device($request))]);
    }

    public function destroy(Request $request, string $sid): JsonResponse
    {
        return response()->json(['ended' => $this->sessions->revokeForAgent($this->device($request), $sid)]);
    }

    /**
     * Pusher-protocol channel auth (Reverb speaks it), for this computer's
     * own channel only: HMAC-SHA256 over "<socket_id>:<channel>" with the
     * app secret, as Laravel's broadcasters sign it for browsers.
     */
    public function auth(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $body = json_decode($request->getContent() ?: '{}', true);
        $socketId = is_array($body) ? ($body['socket_id'] ?? null) : null;
        $channel = is_array($body) ? ($body['channel_name'] ?? null) : null;
        $connection = $this->connection();

        if ($connection === null) {
            throw new AgentApiException(404, 'live_updates_off', 'Live updates are not set up on this server.');
        }

        if (! is_string($socketId) || ! preg_match('/^\d+\.\d+$/', $socketId)) {
            throw new AgentApiException(422, 'invalid_request', 'Missing or invalid `socket_id`.');
        }

        if ($channel !== 'private-'.HubSessionsChanged::agentChannel($device->uuid)) {
            throw new AgentApiException(403, 'forbidden_channel', 'This computer may only listen on its own channel.');
        }

        $signature = hash_hmac('sha256', $socketId.':'.$channel, (string) $connection['secret']);

        return response()->json(['auth' => $connection['key'].':'.$signature]);
    }

    /**
     * How the agent subscribes, or null when broadcasting isn't Reverb or
     * Pusher (the agent then polls).
     *
     * @return array<string, mixed>|null
     */
    private function liveUpdates(SigningDevice $device): ?array
    {
        $connection = $this->connection();

        if ($connection === null) {
            return null;
        }

        $public = (array) config('signature.hub.sessions.live_updates', []);
        $options = (array) ($connection['options'] ?? []);
        $scheme = (string) ($public['scheme'] ?? null ?: ($options['scheme'] ?? 'https'));

        return [
            'protocol' => 'pusher',
            'key'      => (string) $connection['key'],
            'host'     => (string) ($public['host'] ?? null ?: ($options['host'] ?? parse_url((string) config('app.url'), PHP_URL_HOST))),
            'port'     => (int) ($public['port'] ?? null ?: ($options['port'] ?? ($scheme === 'https' ? 443 : 80))),
            'scheme'   => $scheme,
            'channel'  => 'private-'.HubSessionsChanged::agentChannel($device->uuid),
            'event'    => 'hub-sessions.changed',
        ];
    }

    /** @return array<string, mixed>|null  The default broadcaster's settings, when it speaks the Pusher protocol. */
    private function connection(): ?array
    {
        $name = (string) config('broadcasting.default');
        $connection = (array) config("broadcasting.connections.{$name}", []);

        return in_array($connection['driver'] ?? null, ['reverb', 'pusher'], true) && filled($connection['key'] ?? null) && filled($connection['secret'] ?? null)
            ? $connection
            : null;
    }

    private function device(Request $request): SigningDevice
    {
        return $request->attributes->get(AuthenticateAgent::ATTRIBUTE);
    }
}
