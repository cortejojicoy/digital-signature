<?php

namespace Kukux\DigitalSignature\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A web session at the hub, tied to the computer it was created from
 * (docs/hub/sessions.md). Ending the session, or unpairing the computer,
 * ends it here and, through session events, in every app.
 *
 * `sid` is an identifier, not a credential: without the browser's cookie it
 * signs nobody in, so it may appear in events, logs and the agent's list.
 * `session_id` is the Laravel session id (the cookie's value), so it is
 * stored encrypted.
 */
class HubSession extends Model
{
    /** How a session started. */
    public const VIA_PAIRING = 'pairing';

    public const VIA_AGENT_OPEN = 'agent_open';

    public const VIA_AGENT_LOGIN = 'agent_login';

    /** Why a session ended. `signed_out` and `expired` end it; the rest revoke it. */
    public const SIGNED_OUT = 'signed_out';

    public const EXPIRED = 'expired';

    public const DEVICE_UNPAIRED = 'device_unpaired';

    public const SIGN_OUT_EVERYWHERE = 'sign_out_everywhere';

    public const RELEASED = 'released';

    public const SEPARATED = 'separated';

    public const TRANSFERRED = 'transferred';

    /** The person ended it themselves: `session.ended`. Anything else is `session.revoked`. */
    public const ENDED_BY_PERSON = [self::SIGNED_OUT, self::EXPIRED];

    protected $table = 'digital_signature_hub_sessions';

    protected $fillable = [
        'sid', 'user_id', 'personnel_key', 'device_id', 'created_via', 'session_id',
        'browser', 'ip', 'last_seen_at', 'expires_at', 'ended_at', 'end_reason',
    ];

    protected $casts = [
        'session_id'   => 'encrypted',
        'last_seen_at' => 'datetime',
        'expires_at'   => 'datetime',
        'ended_at'     => 'datetime',
    ];

    protected $hidden = ['session_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'));
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(SigningDevice::class, 'device_id');
    }

    /** @param  Builder<self>  $query */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('ended_at')->where('expires_at', '>', now());
    }

    public function isLive(): bool
    {
        return $this->ended_at === null && $this->expires_at->isFuture();
    }
}
