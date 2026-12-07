<?php

namespace Kukux\DigitalSignature\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Open in browser" from the desktop agent: a single-use link, valid for a
 * minute, that signs the browser in as the computer's account
 * (Hub\Sessions\WebSessionHandoff). Only the code's hash is stored.
 */
class HubHandoff extends Model
{
    protected $table = 'digital_signature_hub_handoffs';

    protected $fillable = ['code_hash', 'user_id', 'device_id', 'agent_job_id', 'agent_ip', 'expires_at', 'used_at'];

    protected $casts = [
        'expires_at' => 'datetime',
        'used_at'    => 'datetime',
    ];

    protected $hidden = ['code_hash'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(SigningDevice::class, 'device_id');
    }
}
