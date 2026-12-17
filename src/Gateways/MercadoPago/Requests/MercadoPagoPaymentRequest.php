<?php

namespace PHPay\MercadoPago\Requests;

use PHPay\MercadoPago\Enums\PaymentStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads a Mercado Pago payment into the portable shape.
 *
 * the Pix code comes in the creation response itself, under
 * `point_of_interaction.transaction_data`, so nothing is read afterwards.
 * `transaction_amount` is in reais, and Mercado Pago's own examples send it
 * both as a number and as a string — both are read.
 *
 * this is the `/v1/payments` schema. The newer Orders API (`/v1/orders`)
 * puts the same data elsewhere; the library does not speak it.
 *
 * @see https://www.mercadopago.com.br/developers/pt/reference/online-payments/checkout-api-payments/create-payment/post
 */
final class MercadoPagoPaymentRequest
{
    /**
     * @param array<mixed> $payment the body of `v1/payments` or `v1/payments/{id}`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $payment, ?Money $amount = null): Payment
    {
        $method = self::method(
            PaymentResponse::string($payment, 'payment_type_id'),
            PaymentResponse::string($payment, 'payment_method_id')
        );
        $status = PaymentResponse::string($payment, 'status');

        return new Payment(
            gateway: 'Mercado Pago',
            id: PaymentResponse::id($payment, 'id') ?? '',
            method: $method,
            amount: $amount ?? PaymentResponse::reais($payment, 'transaction_amount'),
            status: $status === null ? null : PaymentStatusEnum::of($status),
            pixCopyPaste: PaymentResponse::string($payment, 'point_of_interaction.transaction_data.qr_code'),
            boletoUrl: $method === Method::BOLETO
                ? PaymentResponse::string($payment, 'transaction_details.external_resource_url')
                : null,
            checkoutUrl: PaymentResponse::string($payment, 'point_of_interaction.transaction_data.ticket_url'),
            expiresAt: PaymentResponse::date($payment, 'date_of_expiration'),
            payload: $payment,
        );
    }

    /**
     * @param string|null $type `payment_type_id`
     * @param string|null $id `payment_method_id`
     * @return Method|null
     */
    private static function method(?string $type, ?string $id): ?Method
    {
        if ($id === 'pix') {
            return Method::PIX;
        }

        return match ($type) {
            'ticket'      => Method::BOLETO,
            'credit_card' => Method::CREDIT_CARD,
            'debit_card'  => Method::DEBIT_CARD,
            default       => null,
        };
    }
}
