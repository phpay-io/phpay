<?php

namespace PHPay\Contracts;

use PHPay\Exceptions\ApiException;
use PHPay\Support\Payment;

/**
 * reading one charge back, by the id a `Payment` carries.
 *
 * a capability of its own and not part of `SupportsPayments`, because not
 * every gateway that creates can look up: the AbacatePay v1 lists billings and
 * fetches none by id, and scanning a list for one would be paging nobody
 * verified. Declaring lookup there would be declaring a capability and
 * throwing from inside it.
 *
 * unlike creation, a failure here throws: it is a read, safe to repeat, and
 * nothing was charged by trying.
 */
interface SupportsPaymentLookup extends SupportsCharges
{
    /**
     * one charge, in the portable shape.
     *
     * @param string $id the `Payment::$id` that gateway returned
     * @return Payment
     * @throws ApiException
     */
    public function findPayment(string $id): Payment;
}
