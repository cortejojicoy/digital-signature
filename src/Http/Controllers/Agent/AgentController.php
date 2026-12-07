<?php

namespace Kukux\DigitalSignature\Http\Controllers\Agent;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Kukux\DigitalSignature\Agent\AgentApiException;
use Kukux\DigitalSignature\Agent\AgentCardService;
use Kukux\DigitalSignature\Agent\AgentJobService;
use Kukux\DigitalSignature\Agent\AgentPairingService;
use Kukux\DigitalSignature\Agent\AgentPresenceService;
use Kukux\DigitalSignature\Http\Middleware\AuthenticateAgent;
use Kukux\DigitalSignature\Models\SigningDevice;
use Kukux\DigitalSignature\Support\SignatureMode;

/**
 * Every endpoint the desktop agent calls, under /signature/agent.
 *
 * Errors are always the protocol's `{"error":{"code","message"}}` (see
 * AgentApiException) and never a redirect — the agent refuses redirects, so
 * nothing here uses $request->validate().
 *
 * Wire contract: digital-signature-agent/docs/protocol.md.
 */
class AgentController extends Controller
{
    public function __construct(
        private readonly AgentPairingService $pairings,
        private readonly AgentJobService $jobs,
        private readonly AgentPresenceService $presenceChecks,
    ) {}

    // ── Pairing (unauthenticated: the code and the proofs carry the trust) ──

    public function lookup(Request $request): JsonResponse
    {
        return response()->json($this->pairings->lookup($this->string($request, 'user_code', 16)));
    }

    public function claim(Request $request, string $pairing): JsonResponse
    {
        return response()->json($this->pairings->claim($pairing, $this->body($request), $request->ip()));
    }

    public function poll(Request $request, string $pairing): JsonResponse
    {
        return response()->json($this->pairings->poll($pairing, $this->string($request, 'poll_secret', 128)));
    }

    // ── Authenticated (bearer + X-Agent-Proof) ──

    public function status(Request $request): JsonResponse
    {
        $device = $this->device($request);
        $user = $device->user;

        // Where else this account can sign (multi-app-pairing-plan.md §7.4).
        $others = SigningDevice::query()
            ->where('user_id', $device->user_id)
            ->whereKeyNot($device->id)
            ->active()
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (SigningDevice $other) => [
                'uuid'         => $other->uuid,
                'label'        => $other->displayName(),
                'device_type'  => $other->deviceType()->value,
                'last_used_at' => $other->last_used_at?->toIso8601String(),
            ])
            ->all();

        $status = [
            'device'        => ['uuid' => $device->uuid, 'label' => $device->displayName(), 'status' => $device->status],
            'user'          => ['id' => (string) $device->user_id, 'name' => (string) ($user->name ?? $user->email ?? '')],
            'other_devices' => $others,
        ];

        // Only the hub has "Open in browser" and the session list
        // (docs/hub/sessions.md); a standalone server's status is unchanged.
        if (SignatureMode::isHub()) {
            $status['features'] = ['web_sessions' => true];
        }

        return response()->json($status);
    }

    /** Still 204 with no body: the agent only looks for 2xx or 401. */
    public function unpair(Request $request): Response
    {
        $this->pairings->unpairFromAgent($this->device($request));

        return response()->noContent();
    }

    public function claimJob(Request $request, string $job): JsonResponse
    {
        return response()->json($this->jobs->claim($this->device($request), $job, $this->string($request, 'link_token', 128)));
    }

    public function completeJob(Request $request, string $job): JsonResponse
    {
        return response()->json($this->jobs->complete($this->device($request), $job, $this->string($request, 'proof', 2048), $this->card($request)));
    }

    public function rejectJob(Request $request, string $job): JsonResponse
    {
        return response()->json($this->jobs->reject($this->device($request), $job, $this->string($request, 'reason', 32)));
    }

    public function presence(Request $request, string $check): JsonResponse
    {
        return response()->json($this->presenceChecks->report($this->device($request), $check, $this->string($request, 'link_token', 128)));
    }

    // ── Helpers ──

    private function device(Request $request): SigningDevice
    {
        return $request->attributes->get(AuthenticateAgent::ATTRIBUTE);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode($request->getContent() ?: '{}', true);

        if (! is_array($body)) {
            throw new AgentApiException(400, 'invalid_json', 'The request body must be a JSON object.');
        }

        return $body;
    }

    /**
     * The card tap a job completion may carry (AgentCardService): the
     * digest and reader transport exactly as specified, the card type
     * normalised to `unknown` when it is one this server doesn't know.
     *
     * @return array{digest: string, transport: string, card_type: string}|null
     */
    private function card(Request $request): ?array
    {
        $card = $this->body($request)['card'] ?? null;

        if ($card === null) {
            return null;
        }

        if (! is_array($card) || array_is_list($card)) {
            throw new AgentApiException(422, 'invalid_request', 'Missing or invalid `card`.');
        }

        $digest = $card['digest'] ?? null;
        $transport = $card['transport'] ?? null;
        $type = $card['card_type'] ?? null;

        if (! is_string($digest) || ! preg_match('/^[0-9a-f]{64}$/', $digest)) {
            throw new AgentApiException(422, 'invalid_request', 'Missing or invalid `card.digest`.');
        }

        if (! is_string($transport) || ! in_array($transport, AgentCardService::TRANSPORTS, true)) {
            throw new AgentApiException(422, 'invalid_request', 'Missing or invalid `card.transport`.');
        }

        if ($type !== null && (! is_string($type) || strlen($type) > 32)) {
            throw new AgentApiException(422, 'invalid_request', 'Invalid `card.card_type`.');
        }

        return [
            'digest'    => $digest,
            'transport' => $transport,
            'card_type' => in_array($type, AgentCardService::CARD_TYPES, true) ? $type : 'unknown',
        ];
    }

    private function string(Request $request, string $key, int $max): string
    {
        $value = $this->body($request)[$key] ?? '';

        if (! is_string($value) || $value === '' || strlen($value) > $max) {
            throw new AgentApiException(422, 'invalid_request', "Missing or invalid `{$key}`.");
        }

        return $value;
    }
}
