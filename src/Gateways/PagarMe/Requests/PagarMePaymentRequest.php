<?php

namespace PHPay\PagarMe\Requests;

use PHPay\PagarMe\Enums\ChargeStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads a Pagar.me order into the portable shape.
 *
 * the id is the **order's** (`or_…`), not the charge's (`ch_…`): it is the
 * one that exists for every method on creation, and the one `find()` takes.
 * The state, the Pix code and the billet live on the first charge's last
 * transaction.
 *
 * `last_transaction.barcode` is a URL to an image of the barcode, not its
 * digits — the digitable line is `line`, and that is the one read here.
 *
 * @see https://docs.pagar.me/reference/pix-2
 * @see https://docs.pagar.me/reference/boleto-1
 */
final class PagarMePaymentRequest
{
    /**
     * @param array<mixed> $order the body of `orders` or `orders/{id}`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $order, ?Money $amount = null): Payment
    {
        $charge      = PaymentResponse::path($order, 'charges.0');
        $charge      = is_array($charge) ? $charge : [];
        $transaction = PaymentResponse::path($charge, 'last_transaction');
        $transaction = is_array($transaction) ? $transaction : [];
        $method      = self::method(PaymentResponse::string($charge, 'payment_method'));
        $status      = PaymentResponse::string($charge, 'status');

        return new Payment(
            gateway: 'Pagar.me',
            id: PaymentResponse::id($order, 'id') ?? '',
            method: $method,
            amount: $amount ?? PaymentResponse::centavos($order, 'amount'),
            status: $status === null ? null : ChargeStatusEnum::of($status),
            pixCopyPaste: $method === Method::PIX ? PaymentResponse::string($transaction, 'qr_code') : null,
            boletoLine: $method === Method::BOLETO ? PaymentResponse::string($transaction, 'line') : null,
            boletoUrl: $method === Method::BOLETO
                ? (PaymentResponse::string($transaction, 'pdf') ?? PaymentResponse::string($transaction, 'url'))
                : null,
            expiresAt: $method === Method::BOLETO
                ? PaymentResponse::date($transaction, 'due_at')
                : PaymentResponse::date($transaction, 'expires_at'),
            payload: $order,
        );
    }

    /**
     * @param string|null $paymentMethod
     * @return Method|null
     */
    private static function method(?string $paymentMethod): ?Method
    {
        return match ($paymentMethod) {
            'pix'         => Method::PIX,
            'boleto'      => Method::BOLETO,
            'credit_card' => Method::CREDIT_CARD,
            'debit_card'  => Method::DEBIT_CARD,
            default       => null,
        };
    }
}
