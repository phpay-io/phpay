<?php

namespace PHPay\Cielo\Requests;

use PHPay\Cielo\Enums\SaleStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads a Cielo sale into the portable shape.
 *
 * everything lives under `Payment`, and the status is an integer. The Pix
 * code comes on **creation** (`Payment.QrCodeString`) and is absent from the
 * lookup sample Cielo documents, so a payment found later may have no code —
 * keep the one returned on creation.
 *
 * an unpaid Pix whose QR expired stays at status 12 (pending) until it is
 * voided: Cielo does not move it to expired by itself.
 *
 * @see https://docs.cielo.com.br/ecommerce-cielo/v3.0-en/reference/create-pix-cielo2
 * @see https://docs.cielo.com.br/ecommerce-cielo/v3.0-en/reference/transactional-status
 */
final class CieloPaymentRequest
{
    /**
     * @param array<mixed> $sale the body of `1/sales` or `1/sales/{PaymentId}`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $sale, ?Money $amount = null): Payment
    {
        $status = PaymentResponse::path($sale, 'Payment.Status');

        return new Payment(
            gateway: 'Cielo',
            id: PaymentResponse::id($sale, 'Payment.PaymentId') ?? '',
            method: self::method(PaymentResponse::string($sale, 'Payment.Type')),
            amount: $amount ?? PaymentResponse::centavos($sale, 'Payment.Amount'),
            status: is_int($status) ? SaleStatusEnum::of($status) : null,
            pixCopyPaste: PaymentResponse::string($sale, 'Payment.QrCodeString'),
            payload: $sale,
        );
    }

    /**
     * @param string|null $type
     * @return Method|null
     */
    private static function method(?string $type): ?Method
    {
        return match ($type) {
            'Pix'        => Method::PIX,
            'Boleto'     => Method::BOLETO,
            'CreditCard' => Method::CREDIT_CARD,
            'DebitCard'  => Method::DEBIT_CARD,
            default      => null,
        };
    }
}
