<?php

namespace Kukux\DigitalSignature\Exceptions;

use RuntimeException;

/**
 * signature.devices.rfid.enabled without the salt and pepper it can't work
 * without, or with a salt too short to be one. Thrown when a job that needs
 * a card is created, so the server fails before any agent is asked to tap.
 */
class RfidMisconfiguredException extends RuntimeException
{
    public static function missing(string $key): self
    {
        return new self(sprintf(
            'UPLB ID cards are enabled (SIGNATURE_AGENT_RFID), but %s is not set. Generate it with the '
            .'one-liner in config/signature.php (devices.rfid), or set SIGNATURE_AGENT_RFID=false.',
            $key,
        ));
    }

    public static function shortSalt(): self
    {
        return new self(
            'SIGNATURE_AGENT_RFID_SALT must be base64url for at least 16 random bytes (32 recommended). '
            .'Generate one with the one-liner in config/signature.php (devices.rfid).'
        );
    }
}
