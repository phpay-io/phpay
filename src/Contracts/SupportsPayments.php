<?php

namespace PHPay\Contracts;

use PHPay\Exceptions\{ApiException, ValidationException};
use PHPay\Support\{ChargeIntent, Payment};

/**
 * creating a charge from a portable description, and reading the answer in a
 * portable shape.
 *
 * `SupportsChargeIntents` made the request portable and left the response as
 * each gateway's own array, which is what `createCharge()` still returns and
 * keeps returning in this major: changing its return type would break whoever
 * reads it as an array, and whoever implements that interface. This one is the
 * same operation with a `Payment` on the way back.
 *
 * after the write succeeds, nothing here throws. A gateway that needs a read
 * after the write to fill the payable data reports a failed read in
 * `Payment::$missing` — see `Payment::isComplete()` for why an exception there
 * would be the double charge the retry policy exists to prevent.
 */
interface SupportsPayments extends SupportsChargeIntents
{
    /**
     * create a charge from a portable description.
     *
     * @param ChargeIntent $intent
     * @return Payment
     * @throws ValidationException|ApiException
     */
    public function createPayment(ChargeIntent $intent): Payment;
}
