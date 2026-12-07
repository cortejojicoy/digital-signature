<?php

namespace Kukux\DigitalSignature\Hub\Sessions;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Kukux\DigitalSignature\Agent\AgentApiException;
use Kukux\DigitalSignature\Agent\AgentJobService;
use Kukux\DigitalSignature\Agent\AgentServer;
use Kukux\DigitalSignature\Events\AgentJobUpdated;
use Kukux\DigitalSignature\Hub\Identity\BrowserLabel;
use Kukux\DigitalSignature\Hub\Identity\HubLoginService;
use Kukux\DigitalSignature\Hub\Identity\IdentityException;
use Kukux\DigitalSignature\Hub\OAuth\HubOAuthServer;
use Kukux\DigitalSignature\Models\AgentJob;
use Kukux\DigitalSignature\Models\HubBlock;
use Kukux\DigitalSignature\Models\HubHandoff;
use Kukux\DigitalSignature\Models\HubSession;
use Kukux\DigitalSignature\Models\Identity;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Models\SigningDevice;

/**
 * "Open in browser" from the desktop agent (docs/hub/sessions.md):
 *
 *   request()  agent    POST agent/web-sessions: a `web_session` job,
 *                       already claimed by this computer
 *   (agent)             Touch ID / Windows Hello, then the existing
 *                       jobs/{uuid}/complete with a proof over
 *                       v1|web_session|<nonce>|<user_id>|<payload_hash>
 *   issue()    server   on that completion: a single-use link, valid
 *                       hub.sessions.handoff_ttl seconds, in the response
 *   redeem()   browser  GET hub/handoff/{code}: signed in as the computer's
 *                       account, a hub session tied to the computer
 *
 * The link is the one new secret: 48 random bytes, stored only as a hash,
 * spent once, and refused from another network than the agent's request
 * unless hub.sessions.handoff_same_network is off. Every use is audited.
 */
class WebSessionHandoff
{
    public const PURPOSE = 'web_session';

    public function __construct(
        private readonly AgentJobService $jobs,
        private readonly HubSessions $sessions,
    ) {}

    /**
     * @return array<string, mixed>  AgentJobService::payload()
     *
     * @throws AgentApiException
     */
    public function request(SigningDevice $device): array
    {
        if (! $this->mayLogIn((int) $device->user_id) || HubBlock::isBlocked($device->hardware_id_hash)) {
            throw new AgentApiException(409, 'web_session_unavailable', 'This computer\'s account can no longer sign in to '.config('app.name').'.');
        }

        return DB::transaction(function () use ($device) {
            $request = AgentServer::token();

            [$job] = $this->jobs->create(
                (int) $device->user_id,
                self::PURPOSE,
                'Open '.config('app.name').' in your browser',
                self::payloadHash($device, $request),
                ['ttl' => 120, 'meta' => ['web_session' => ['request' => $request]]],
            );

            // Claimed by this computer straight away: it asked for it.
            $job->update([
                'status'          => 'claimed',
                'device_id'       => $device->id,
                'link_token_hash' => null,
                'claimed_at'      => now(),
            ]);

            event(new AgentJobUpdated($job));

            return $this->jobs->payload($job->refresh());
        });
    }

    public static function payloadHash(SigningDevice $device, string $request): string
    {
        return hash('sha256', implode('|', [self::PURPOSE, $device->uuid, $request]));
    }

    /**
     * The completed job's link (AgentJobService::complete() adds it to the
     * response).
     *
     * @return array{handoff_url: string, handoff_expires_at: string}
     */
    public function issue(AgentJob $job, SigningDevice $device): array
    {
        $code = HubOAuthServer::random();
        $ttl = max(10, (int) config('signature.hub.sessions.handoff_ttl', 60));

        $handoff = HubHandoff::create([
            'code_hash'    => hash('sha256', $code),
            'user_id'      => $device->user_id,
            'device_id'    => $device->id,
            'agent_job_id' => $job->id,
            'agent_ip'     => request()->ip(),
            'expires_at'   => now()->addSeconds($ttl),
        ]);

        return [
            'handoff_url'        => route('signature.hub.handoff', ['code' => $code]),
            'handoff_expires_at' => $handoff->expires_at->toIso8601String(),
        ];
    }

    /**
     * The browser opened the link: sign it in, once.
     *
     * @throws IdentityException
     */
    public function redeem(Session $session, string $code, ?string $ip, ?string $userAgent): HubSession
    {
        $handoff = HubHandoff::query()->where('code_hash', hash('sha256', $code))->first();

        if ($handoff === null) {
            throw new IdentityException('This link is not valid. Open it again from UPLB Signature on your computer.', 'handoff_not_found');
        }

        $spent = HubHandoff::query()->whereKey($handoff->id)->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['used_at' => now(), 'updated_at' => now()]);

        if ($spent !== 1) {
            throw new IdentityException('This link was already used or has expired. Open it again from UPLB Signature on your computer.', 'handoff_used');
        }

        $device = $handoff->device;
        $userId = (int) $handoff->user_id;

        if (! $device instanceof SigningDevice || ! $device->isActive() || $device->kind !== 'agent' || (int) $device->user_id !== $userId) {
            throw new IdentityException('This computer is no longer paired. Pair it again to sign in.', 'handoff_unavailable');
        }

        if (! $this->mayLogIn($userId) || HubBlock::isBlocked($device->hardware_id_hash)) {
            throw new IdentityException('This computer\'s account can no longer sign in.', 'handoff_unavailable');
        }

        $differs = $ip !== null && $handoff->agent_ip !== null && ! HubLoginService::sameNetwork($ip, $handoff->agent_ip);
        $refused = $differs && config('signature.hub.sessions.handoff_same_network', true);

        $this->audit($handoff, $device, $ip, $userAgent, $differs, $refused);

        if ($refused) {
            throw new IdentityException('This link was opened on another network than your computer. Sign in from the website instead.', 'network_differs');
        }

        // Already signed in here as this account, from this computer: keep that session.
        $current = $this->sessions->current($session);

        if ($current !== null && $current->isLive() && (int) Auth::id() === $userId && (int) $current->device_id === (int) $device->id) {
            return $current;
        }

        if (Auth::check()) {
            Auth::logout();
        }

        Auth::loginUsingId($userId);
        $session->regenerate();

        return $this->sessions->start($session, $userId, $device, HubSession::VIA_AGENT_OPEN, $ip, $userAgent);
    }

    private function audit(HubHandoff $handoff, SigningDevice $device, ?string $ip, ?string $userAgent, bool $differs, bool $refused): void
    {
        SignatureAudit::record(SignatureAudit::LOGIN_AGENT_OPEN, [
            'subject_user_id' => $handoff->user_id,
            'actor_user_id'   => $handoff->user_id,
            'device_id'       => $device->id,
            'ip'              => $ip,
            'user_agent'      => $userAgent,
            'context'         => array_filter([
                'job'             => AgentJob::query()->whereKey($handoff->agent_job_id)->value('uuid'),
                'purpose'         => self::PURPOSE,
                'browser'         => BrowserLabel::from($userAgent),
                'agent_ip'        => $handoff->agent_ip,
                'network_differs' => $differs ? true : null,
                'refused'         => $refused ? 'network_differs' : null,
                'presence'        => $device->user_presence ? ($device->platform === 'Windows' ? 'Windows Hello' : 'Touch ID') : null,
            ], fn ($v) => $v !== null),
        ]);
    }

    /** Retired, separated and rejected accounts never sign in again. */
    private function mayLogIn(int $userId): bool
    {
        $identity = Identity::forUser($userId);

        return $identity === null || $identity->isUsable();
    }
}
