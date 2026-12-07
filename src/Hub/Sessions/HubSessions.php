<?php

namespace Kukux\DigitalSignature\Hub\Sessions;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kukux\DigitalSignature\Hub\Events\HubEvents;
use Kukux\DigitalSignature\Hub\Identity\BrowserLabel;
use Kukux\DigitalSignature\Models\HubSession;
use Kukux\DigitalSignature\Models\Identity;
use Kukux\DigitalSignature\Models\SignatureAudit;
use Kukux\DigitalSignature\Models\SigningDevice;
use Kukux\DigitalSignature\Support\SignatureMode;
use Throwable;

/**
 * Web sessions tied to the paired computer (docs/hub/sessions.md).
 *
 *   start()             a browser signed in: from pairing, from "Sign in with
 *                       your computer", or "Open in browser" in the agent
 *   check()             EnsureHubSessionActive, each request: still live?
 *   end()               the browser signed out, or its time ran out
 *   revokeForDevice()   the computer was unpaired or released
 *   revokeForUser()     the person was separated, or moved to a new computer
 *   revokeForAgent()    "Sign out everywhere" (or one browser) in the agent
 *
 * The database is the truth. A per-sid cache answers check() between
 * database reads (once a minute per session), and revoking writes `ended`
 * into it at once, so the next request of a revoked browser is refused
 * without waiting. Revoking also deletes the Laravel session from its store.
 *
 * Every start and end is a session event for the other apps (HubEvents),
 * and a live update for the agent and open tabs (HubSessionsChanged).
 */
class HubSessions
{
    /** The hub session id in the Laravel session. */
    public const SESSION_KEY = 'signature.hub.sid';

    /** How often check() reads the row: last seen, idle time, the Laravel session id. */
    private const READ_EVERY = 60;

    public function __construct(private readonly HubEvents $events) {}

    public static function enabled(): bool
    {
        return SignatureMode::isHub();
    }

    /**
     * A browser just signed in (after the session id was regenerated).
     *
     * @param  string  $via  HubSession::VIA_*
     */
    public function start(Session $session, int $userId, ?SigningDevice $device, string $via, ?string $ip, ?string $userAgent): HubSession
    {
        $sub = $this->subFor($userId);

        $row = DB::transaction(function () use ($session, $userId, $device, $via, $ip, $userAgent, $sub) {
            $row = HubSession::create([
                'sid'           => 'hs_'.Str::ulid(),
                'user_id'       => $userId,
                'personnel_key' => $sub,
                'device_id'     => $device?->id,
                'created_via'   => $via,
                'session_id'    => $session->getId(),
                'browser'       => Str::limit(BrowserLabel::from($userAgent), 120, ''),
                'ip'            => $ip,
                'last_seen_at'  => now(),
                'expires_at'    => now()->addSeconds(max(60, (int) config('signature.hub.sessions.absolute', 43200))),
            ]);

            $this->events->record('session', 'session.started', $sub, $userId, array_filter([
                'sid'         => $row->sid,
                'device_uuid' => $device?->uuid,
                'via'         => $via,
            ], fn ($v) => $v !== null));

            return $row;
        });

        $session->put(self::SESSION_KEY, $row->sid);
        $this->remember($row->sid, 'live');
        $this->announce($userId, $device?->uuid, 'started', [$row->sid], null);

        return $row;
    }

    /** The live hub session this browser holds, if any. */
    public function current(Session $session): ?HubSession
    {
        $sid = $session->get(self::SESSION_KEY);

        return is_string($sid) ? HubSession::query()->where('sid', $sid)->first() : null;
    }

    /**
     * Is this browser's hub session still live? Reads the row at most once a
     * minute: marks it seen, keeps its Laravel session id current, and ends
     * it when it has been idle or open too long.
     */
    public function check(Session $session, string $sid, int $userId): bool
    {
        $cached = Cache::get($this->cacheKey($sid));

        if ($cached === 'ended') {
            return false;
        }

        if ($cached === 'live' && ! Cache::add($this->seenKey($sid), true, self::READ_EVERY)) {
            return true;
        }

        $row = HubSession::query()->where('sid', $sid)->first();

        if ($row === null || (int) $row->user_id !== $userId || $row->ended_at !== null) {
            $this->remember($sid, 'ended');

            return false;
        }

        $idle = max(60, (int) config('signature.hub.sessions.idle', 7200));

        if ($row->expires_at->isPast() || ($row->last_seen_at !== null && $row->last_seen_at->lt(now()->subSeconds($idle)))) {
            $this->end($row, HubSession::EXPIRED);

            return false;
        }

        $changes = ['last_seen_at' => now()];

        if ($row->session_id !== $session->getId()) {
            $changes['session_id'] = $session->getId();
        }

        $row->update($changes);
        $this->remember($sid, 'live');
        Cache::put($this->seenKey($sid), true, self::READ_EVERY);

        return true;
    }

    /**
     * End one session. `signed_out` and `expired` are the person's own
     * (session.ended); any other reason is a revocation (session.revoked).
     */
    public function end(HubSession $row, string $reason): bool
    {
        $ended = HubSession::query()->whereKey($row->id)->whereNull('ended_at')
            ->update(['ended_at' => now(), 'end_reason' => $reason, 'updated_at' => now()]);

        if ($ended !== 1) {
            return false;
        }

        $row->refresh();
        $this->remember($row->sid, 'ended');
        $this->destroyLaravelSession($row);

        $this->events->record(
            'session',
            in_array($reason, HubSession::ENDED_BY_PERSON, true) ? 'session.ended' : 'session.revoked',
            $row->personnel_key,
            (int) $row->user_id,
            array_filter([
                'sid'         => $row->sid,
                'device_uuid' => $row->device?->uuid,
                'reason'      => $reason,
            ], fn ($v) => $v !== null),
        );

        $this->announce((int) $row->user_id, $row->device?->uuid, 'ended', [$row->sid], $reason);

        return true;
    }

    /** The computer was unpaired or released: every browser it signed in. */
    public function revokeForDevice(SigningDevice $device, string $reason, ?int $actorId = null): int
    {
        if (! self::enabled()) {
            return 0;
        }

        return $this->revoke(
            HubSession::query()->where('device_id', $device->id)->whereNull('ended_at')->get(),
            $reason,
            (int) $device->user_id,
            $actorId,
            $device,
        );
    }

    /** The person was separated, or moved to a new computer: every browser of the account. */
    public function revokeForUser(int $userId, string $reason, ?int $actorId = null): int
    {
        if (! self::enabled()) {
            return 0;
        }

        return $this->revoke(
            HubSession::query()->where('user_id', $userId)->whereNull('ended_at')->get(),
            $reason,
            $userId,
            $actorId,
            null,
        );
    }

    /**
     * "Sign out everywhere" in the agent, or one browser (`$sid`). Only the
     * sessions this computer created: another computer's are not its to end.
     */
    public function revokeForAgent(SigningDevice $device, ?string $sid = null): int
    {
        $query = HubSession::query()->where('device_id', $device->id)->whereNull('ended_at');

        if ($sid !== null) {
            $query->where('sid', $sid);
        }

        return $this->revoke($query->get(), HubSession::SIGN_OUT_EVERYWHERE, (int) $device->user_id, (int) $device->user_id, $device);
    }

    /**
     * What the agent lists: the live sessions this computer created.
     *
     * @return Collection<int, HubSession>
     */
    public function forDevice(SigningDevice $device): Collection
    {
        return HubSession::query()
            ->where('device_id', $device->id)
            ->live()
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  Collection<int, HubSession>  $rows
     */
    private function revoke(Collection $rows, string $reason, int $userId, ?int $actorId, ?SigningDevice $device): int
    {
        $ended = $rows->filter(fn (HubSession $row) => $this->end($row, $reason))->values();

        if ($ended->isNotEmpty()) {
            SignatureAudit::record(SignatureAudit::HUB_SESSIONS_REVOKED, [
                'subject_user_id' => $userId,
                'actor_user_id'   => $actorId,
                'device_id'       => $device?->id,
                'context'         => [
                    'reason'   => $reason,
                    'count'    => $ended->count(),
                    'sids'     => $ended->pluck('sid')->all(),
                    'browsers' => $ended->pluck('browser')->filter()->unique()->values()->all(),
                ],
            ]);
        }

        return $ended->count();
    }

    /** Signed out at once, not at the next request: the session is gone from its store. */
    private function destroyLaravelSession(HubSession $row): void
    {
        $id = $row->session_id;

        if (! is_string($id) || $id === '') {
            return;
        }

        try {
            app('session')->driver()->getHandler()->destroy($id);
        } catch (Throwable $e) {
            // EnsureHubSessionActive refuses it anyway, from the cache and the row.
            report($e);
        }
    }

    /**
     * @param  'started'|'ended'  $what
     * @param  list<string>  $sids
     */
    private function announce(int $userId, ?string $deviceUuid, string $what, array $sids, ?string $reason): void
    {
        DB::afterCommit(function () use ($userId, $deviceUuid, $what, $sids, $reason) {
            try {
                broadcast(new HubSessionsChanged($userId, $deviceUuid, $what, $sids, $reason));
            } catch (Throwable $e) {
                // A stopped websocket server must never get in the way of the
                // change itself: the agent polls, and the tab checks on its next request.
                logger()->debug('Could not announce a hub session change: '.$e->getMessage());
            }
        });
    }

    private function subFor(int $userId): ?string
    {
        return Identity::query()->where('user_id', $userId)->value('personnel_key');
    }

    private function remember(string $sid, string $state): void
    {
        $ttl = $state === 'ended'
            ? max(60, (int) config('signature.hub.sessions.absolute', 43200))
            : self::READ_EVERY * 2;

        Cache::put($this->cacheKey($sid), $state, $ttl);
    }

    private function cacheKey(string $sid): string
    {
        return 'signature:hub-sid:'.$sid;
    }

    private function seenKey(string $sid): string
    {
        return 'signature:hub-sid-seen:'.$sid;
    }
}
