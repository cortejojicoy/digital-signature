<?php

namespace Kukux\DigitalSignature\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Client mode: one of this app's sessions, and the hub session it came from
 * (Client\HubClientSessions). When the hub says that session ended, this
 * app's session ends with it.
 */
class HubClientSession extends Model
{
    protected $table = 'digital_signature_hub_client_sessions';

    protected $fillable = ['sid', 'sub', 'user_id', 'device_uuid', 'session_id', 'ended_at', 'end_reason'];

    protected $casts = [
        'session_id' => 'encrypted',
        'ended_at'   => 'datetime',
    ];

    protected $hidden = ['session_id'];
}
