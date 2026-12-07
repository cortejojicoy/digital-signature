<?php

namespace Kukux\DigitalSignature\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A UPLB ID card bound to an account. See Agent\AgentCardService.
 *
 * The row holds HMAC(pepper, card digest), never the card's UID or the
 * digest itself; `hint` (the digest's first 4 hex, uppercase) is what people
 * see: "card 63F2". A user has at most one active card: the row with no
 * revoked_at.
 */
class RfidCard extends Model
{
    public const ASSURANCE_SELF = 'self';

    public const ASSURANCE_IN_PERSON = 'in_person';

    public const ASSURANCE_REGISTRY = 'registry';

    protected $table = 'digital_signature_rfid_cards';

    protected $fillable = [
        'user_id', 'digest_hmac', 'hint', 'card_type', 'transport', 'device_id',
        'assurance', 'verified_by', 'verified_at',
        'bound_at', 'revoked_at', 'revoked_reason',
    ];

    protected $casts = [
        'verified_at' => 'datetime',
        'bound_at'    => 'datetime',
        'revoked_at'  => 'datetime',
    ];

    protected $hidden = ['digest_hmac'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'));
    }

    /** The paired computer the card was tapped on to bind it. */
    public function device(): BelongsTo
    {
        return $this->belongsTo(SigningDevice::class, 'device_id');
    }

    /** Who checked the physical card against its holder (assurance in_person). */
    public function verifier(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'verified_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }

    public function scopeRevoked(Builder $query): Builder
    {
        return $query->whereNotNull('revoked_at');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isVerified(): bool
    {
        return in_array($this->assurance, [self::ASSURANCE_IN_PERSON, self::ASSURANCE_REGISTRY], true);
    }

    /** "card 63F2" */
    public function label(): string
    {
        return 'card '.$this->hint;
    }

    /**
     * What the card is called: "UPLB ID" unless
     * signature.devices.rfid.card_label says otherwise. Sent to the agent
     * as the job's `rfid.label`.
     */
    public static function cardLabel(): string
    {
        $label = trim((string) config('signature.devices.rfid.card_label', 'UPLB ID'));

        return $label === '' ? 'UPLB ID' : mb_substr($label, 0, 40);
    }

    public function assuranceLabel(): string
    {
        return self::describeAssurance($this->assurance);
    }

    /** "UPLB ID card 63F2 (self-enrolled)" */
    public function summary(): string
    {
        return self::describe($this->hint, $this->assurance);
    }

    public static function describeAssurance(?string $assurance): string
    {
        return match ($assurance) {
            self::ASSURANCE_IN_PERSON => 'verified in person',
            self::ASSURANCE_REGISTRY  => 'verified against the ID registry',
            default                   => 'self-enrolled',
        };
    }

    /** What a signature shows for the card it was approved with. */
    public static function describe(string $hint, ?string $assurance): string
    {
        return self::cardLabel()." card {$hint} (".self::describeAssurance($assurance).')';
    }

    public static function transportLabel(?string $transport): string
    {
        return $transport === 'hid_wedge' ? 'keyboard-type reader' : 'PC/SC reader';
    }
}
