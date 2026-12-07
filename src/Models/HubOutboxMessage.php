<?php

namespace Kukux\DigitalSignature\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An event the hub has yet to publish (Hub\Events\HubEvents). Written in the
 * same transaction as the change it describes; `signature:hub-relay` sends
 * it and stamps `published_at`.
 */
class HubOutboxMessage extends Model
{
    protected $table = 'digital_signature_hub_outbox';

    protected $fillable = ['event_id', 'topic', 'message_key', 'type', 'payload', 'attempts', 'last_error', 'published_at'];

    protected $casts = [
        'payload'      => 'array',
        'published_at' => 'datetime',
    ];
}
