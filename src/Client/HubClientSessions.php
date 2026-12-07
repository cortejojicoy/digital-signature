<?php

namespace Kukux\DigitalSignature\Client;

use Illuminate\Contracts\Session\Session;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kukux\DigitalSignature\Models\HubClientSession;
use Kukux\DigitalSignature\Models\HubEvent;
use Throwable;

/**
 * Client mode: this app's sessions follow the hub sessions they came from
 * (docs/hub/sessions.md, "In each app").
 *
 *   remember()  "Sign in with UPLB Signature" finished: this session came
 *               from hub session `sid` (the hub's token response says so)
 *   check()     EnsureHubSessionLive, each request
 *   handle()    a session.ended / session.revoked event, from Kafka
 *               (signature:hub-consume) or a webhook: end every session here
 *               that came from it
 *
 * The same event can arrive both ways, and Kafka delivers at least once, so
 * each event id is handled once (HubEvent). Ending is idempotent anyway.
 */
class HubClientSessions
{
    public const SESSION_KEY = 'signature.hub.sid';

    public const EVENTS = ['session.ended', 'session.revoked'];

    private const READ_EVERY = 60;

    public function remember(Session $session, string $sid, ?string $sub, int $userId, ?string $deviceUuid): HubClientSession
    {
        $row = HubClientSession::create([
            'sid'         => $sid,
            'sub'         => $sub,
            'user_id'     => $userId,
            'device_uuid' => $deviceUuid,
            'session_id'  => $session->getId(),
        ]);

        $session->put(self::SESSION_KEY, $sid);
        Cache::put($this->cacheKey($sid), 'live', self::READ_EVERY * 2);

        return $row;
    }

    /**
     * Is the hub session behind this session still live, as far as this app
     * has heard? Reads its row at most once a minute, keeping the stored
     * Laravel session id current (it changes when the session regenerates).
     */
    public function check(Session $session, string $sid): bool
    {
        $cached = Cache::get($this->cacheKey($sid));

        if ($cached === 'ended') {
            return false;
        }

        if ($cached === 'live' && ! Cache::add($this->seenKey($sid), true, self::READ_EVERY)) {
            return true;
        }

        $rows = HubClientSession::query()->where('sid', $sid)->get();

        if ($rows->isNotEmpty() && $rows->every(fn (HubClientSession $row) => $row->ended_at !== null)) {
            Cache::put($this->cacheKey($sid), 'ended', 86400);

            return false;
        }

        // Ours is the row with the old session id, or the newest.
        $mine = $rows->first(fn (HubClientSession $row) => $row->ended_at === null && $row->session_id === $session->getId())
            ?? $rows->whereNull('ended_at')->sortByDesc('id')->first();

        if ($mine !== null && $mine->session_id !== $session->getId()) {
            $mine->update(['session_id' => $session->getId()]);
        }

        Cache::put($this->cacheKey($sid), 'live', self::READ_EVERY * 2);
        Cache::put($this->seenKey($sid), true, self::READ_EVERY);

        return true;
    }

    /**
     * A hub session event (docs/hub/sessions.md, "Events"). Returns whether
     * it ended anything here.
     *
     * @param  array<string, mixed>  $message
     */
    public function handle(array $message): bool
    {
        $type = (string) ($message['type'] ?? '');
        $sid = $message['sid'] ?? null;

        if (! in_array($type, self::EVENTS, true) || ! is_string($sid) || $sid === '') {
            return false;
        }

        if (is_string($message['id'] ?? null) && ! $this->firstTime((string) $message['id'], $type)) {
            return false;
        }

        return $this->end($sid, (string) ($message['reason'] ?? ($type === 'session.ended' ? 'signed_out' : 'revoked'))) > 0;
    }

    /** End this app's sessions that came from hub session `sid`. */
    public function end(string $sid, string $reason): int
    {
        Cache::put($this->cacheKey($sid), 'ended', 86400);

        $rows = HubClientSession::query()->where('sid', $sid)->whereNull('ended_at')->get();

        foreach ($rows as $row) {
            $row->update(['ended_at' => now(), 'end_reason' => substr($reason, 0, 30)]);
            $this->destroy($row);
        }

        if ($rows->isNotEmpty()) {
            Log::info('Signed out after the hub session ended.', ['sid' => $sid, 'reason' => $reason, 'sessions' => $rows->count()]);
        }

        return $rows->count();
    }

    private function destroy(HubClientSession $row): void
    {
        $id = $row->session_id;

        if (! is_string($id) || $id === '') {
            return;
        }

        try {
            app('session')->driver()->getHandler()->destroy($id);
        } catch (Throwable $e) {
            // EnsureHubSessionLive refuses it on its next request anyway.
            report($e);
        }
    }

    private function firstTime(string $eventId, string $type): bool
    {
        try {
            HubEvent::create(['event_id' => substr($eventId, 0, 64), 'event' => $type, 'received_at' => now()]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    private function cacheKey(string $sid): string
    {
        return 'signature:hub-client-sid:'.$sid;
    }

    private function seenKey(string $sid): string
    {
        return 'signature:hub-client-sid-seen:'.$sid;
    }
}
