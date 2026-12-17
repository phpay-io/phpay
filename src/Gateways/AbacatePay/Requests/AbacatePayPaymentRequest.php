<?php

namespace PHPay\AbacatePay\Requests;

use PHPay\AbacatePay\Enums\BillingStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads an AbacatePay billing into the portable shape.
 *
 * the billing is a **checkout link** (`data.url`), not a Pix code: the payer
 * chooses and pays on the AbacatePay page, so `checkoutUrl` is the payable
 * data here and `pixCopyPaste` stays null.
 *
 * `data.amount` is marked deprecated in the v1 reference, which is one more
 * reason the amount of the intent wins on creation.
 *
 * there is no lookup: the v1 lists billings and fetches none by id, so this
 * gateway does not declare `SupportsPaymentLookup`.
 *
 * @see https://docs.abacatepay.com/api-reference/criar-uma-nova-cobrança
 */
final class AbacatePayPaymentRequest
{
    /**
     * @param array<mixed> $body the body of `billing/create`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $body, ?Money $amount = null): Payment
    {
        $data   = PaymentResponse::path($body, 'data');
        $data   = is_array($data) ? $data : [];
        $status = PaymentResponse::string($data, 'status');

        return new Payment(
            gateway: 'AbacatePay',
            id: PaymentResponse::id($data, 'id') ?? '',
            method: self::method($data),
            amount: $amount ?? PaymentResponse::centavos($data, 'amount'),
            status: $status === null ? null : BillingStatusEnum::of($status),
            checkoutUrl: PaymentResponse::string($data, 'url'),
            payload: $body,
        );
    }

    /**
     * Pix when it is the only method the billing offers; otherwise the payer
     * still has to choose, and there is no method yet.
     *
     * @param array<mixed> $data
     * @return Method|null
     */
    private static function method(array $data): ?Method
    {
        $methods = PaymentResponse::path($data, 'methods');

        return $methods === ['PIX'] ? Method::PIX : null;
    }
}
