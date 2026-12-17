<?php

namespace PHPay\Rede\Requests;

use PHPay\Rede\Enums\TransactionStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse, PaymentStatus};

/**
 * reads a Rede credit transaction into the portable shape.
 *
 * only creation: the `tid` and the `returnCode` come at the top level of the
 * answer, which is what the library already reads. The lookup is not mapped —
 * Rede's own SDK nests it under `authorization`, but it targets the v1 host
 * and the library speaks v2, and nobody has confirmed v2 keeps the wrapper.
 * Guessing the path would answer an empty payment in silence, so this gateway
 * does not declare `SupportsPaymentLookup`.
 *
 * `00` reads as paid, as everywhere in this gateway — unless the request
 * asked for **no capture**, in which case it is an authorization: money that
 * has not come in yet, and reading it as paid is the mistake
 * `PaymentStatus::AUTHORIZED` exists to prevent.
 */
final class RedePaymentRequest
{
    /**
     * @param array<mixed> $transaction the body of `transactions`
     * @param array<mixed> $sent the body that was sent, for `capture`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $transaction, array $sent = [], ?Money $amount = null): Payment
    {
        $code   = PaymentResponse::string($transaction, 'returnCode');
        $status = $code === null ? null : TransactionStatusEnum::of($code);

        if ($status !== null && $status->isPaid() && ($sent['capture'] ?? true) === false) {
            $status = PaymentStatus::AUTHORIZED;
        }

        return new Payment(
            gateway: 'Rede',
            id: PaymentResponse::id($transaction, 'tid') ?? '',
            method: Method::CREDIT_CARD,
            amount: $amount ?? PaymentResponse::centavos($transaction, 'amount'),
            status: $status,
            payload: $transaction,
        );
    }
}
