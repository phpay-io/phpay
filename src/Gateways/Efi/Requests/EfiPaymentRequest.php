<?php

namespace PHPay\Efi\Requests;

use PHPay\Efi\Enums\ChargeStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads an Efí billet into the portable shape.
 *
 * the Cobranças API puts the same fields in **two different places**: the
 * one-step creation answers them flat under `data` (`data.barcode`,
 * `data.pdf.charge`), and the lookup nests them under
 * `data.payment.banking_billet`. There `data.payment` is an object; on
 * creation it is the string `"banking_billet"`. Both are read.
 *
 * the portable path of the Efí is the billet, never the Pix — that is
 * `pixCharge()`, on the other API. The Pix code read here is the one a
 * *bolix* billet carries, so the same billet can be paid either way.
 *
 * `data.total` is in cents, like every amount of this API.
 *
 * @see https://dev.efipay.com.br/docs/api-cobrancas/boleto/
 */
final class EfiPaymentRequest
{
    /**
     * @param array<mixed> $body the body of `v1/charge/one-step` or `v1/charge/{id}`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $body, ?Money $amount = null): Payment
    {
        $data   = PaymentResponse::path($body, 'data');
        $data   = is_array($data) ? $data : [];
        $billet = PaymentResponse::path($data, 'payment.banking_billet');
        $billet = is_array($billet) ? $billet : $data;
        $status = PaymentResponse::string($data, 'status');

        return new Payment(
            gateway: 'Efí',
            id: PaymentResponse::id($data, 'charge_id') ?? '',
            method: self::method($data),
            amount: $amount ?? PaymentResponse::centavos($data, 'total'),
            status: $status === null ? null : ChargeStatusEnum::of($status),
            pixCopyPaste: PaymentResponse::string($billet, 'pix.qrcode'),
            boletoLine: PaymentResponse::string($billet, 'barcode'),
            boletoUrl: PaymentResponse::string($billet, 'pdf.charge')
                ?? PaymentResponse::string($data, 'billet_link')
                ?? PaymentResponse::string($billet, 'link'),
            expiresAt: PaymentResponse::date($billet, 'expire_at'),
            payload: $body,
        );
    }

    /**
     * the method, from the string of the creation or the object of the lookup.
     *
     * @param array<mixed> $data
     * @return Method|null
     */
    private static function method(array $data): ?Method
    {
        $payment = PaymentResponse::path($data, 'payment');
        $method  = is_array($payment) ? PaymentResponse::string($payment, 'method') : $payment;

        return match ($method) {
            'banking_billet' => Method::BOLETO,
            'credit_card'    => Method::CREDIT_CARD,
            default          => null,
        };
    }
}
