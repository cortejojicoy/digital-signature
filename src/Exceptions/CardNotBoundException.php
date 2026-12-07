<?php

namespace Kukux\DigitalSignature\Exceptions;

use Kukux\DigitalSignature\Models\RfidCard;

/**
 * Signing needs a tap of the signer's UPLB ID card
 * (signature.devices.rfid.require_for_signing), and they have none bound.
 *
 * An UnregisteredDeviceException, so every signing surface that already
 * shows "Device not allowed to sign" shows this message the same way.
 */
class CardNotBoundException extends UnregisteredDeviceException
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? sprintf(
            'Signing needs your %1$s. Bind your %1$s first, from your signing devices.',
            RfidCard::cardLabel(),
        ));
    }
}
