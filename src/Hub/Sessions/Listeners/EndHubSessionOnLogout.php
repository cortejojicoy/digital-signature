<?php

namespace Kukux\DigitalSignature\Hub\Sessions\Listeners;

use Illuminate\Auth\Events\Logout;
use Kukux\DigitalSignature\Hub\Sessions\HubSessions;
use Kukux\DigitalSignature\Models\HubSession;

/**
 * Signing out of the hub in a browser ends that browser's hub session
 * (session.ended), and only that one. It never unpairs the computer.
 */
class EndHubSessionOnLogout
{
    public function __construct(private readonly HubSessions $sessions) {}

    public function handle(Logout $event): void
    {
        if (! HubSessions::enabled() || ! app()->bound('request') || ! request()->hasSession()) {
            return;
        }

        $row = $this->sessions->current(request()->session());

        if ($row !== null && (int) $row->user_id === (int) $event->user?->getAuthIdentifier()) {
            $this->sessions->end($row, HubSession::SIGNED_OUT);
        }
    }
}
