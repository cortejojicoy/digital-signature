<?php

namespace Kukux\DigitalSignature\Hub\Sessions;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Hub sessions started or ended (docs/hub/sessions.md, "Live updates").
 *
 *   signature-agent.{device uuid}   the desktop agent's session list
 *                                   (authorised by AgentSessionsController::auth)
 *   the user's own channel          open tabs: one whose sid ended reloads,
 *                                   and lands on the sign-in page
 *
 * Sent at once, not queued: the person is looking at it.
 */
class HubSessionsChanged implements ShouldBroadcastNow
{
    /**
     * @param  'started'|'ended'  $what
     * @param  list<string>  $sids
     */
    public function __construct(
        public readonly int $userId,
        public readonly ?string $deviceUuid,
        public readonly string $what,
        public readonly array $sids,
        public readonly ?string $reason = null,
    ) {}

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel(self::userChannel($this->userId))];

        if ($this->deviceUuid !== null) {
            $channels[] = new PrivateChannel(self::agentChannel($this->deviceUuid));
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'hub-sessions.changed';
    }

    /** @return array{what: string, sids: list<string>, reason: string|null} */
    public function broadcastWith(): array
    {
        return ['what' => $this->what, 'sids' => $this->sids, 'reason' => $this->reason];
    }

    public static function agentChannel(string $deviceUuid): string
    {
        return 'signature-agent.'.$deviceUuid;
    }

    public static function userChannel(int $userId): string
    {
        return str_replace('{id}', (string) $userId, (string) config('signature.hub.sessions.user_channel', 'App.Models.User.{id}'));
    }
}
