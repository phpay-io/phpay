<?php

namespace PHPay\Asaas\Requests;

use PHPay\Asaas\Enums\InvoiceStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads an Asaas payment into the portable shape.
 *
 * the payment itself carries id, status, value in reais and the invoice page,
 * but **not the payable data**: the Pix code comes from
 * `payments/{id}/pixQrCode` and the billet line from
 * `payments/{id}/identificationField`. The gateway makes those reads and
 * hands their answers here, or null when one failed.
 */
final class AsaasPaymentRequest
{
    /**
     * @param array<mixed> $payment the body of `payments` or `payments/{id}`
     * @param array<mixed>|null $pix the body of `pixQrCode`, null when not read or failed
     * @param array<mixed>|null $boleto the body of `identificationField`, idem
     * @param array<int, string> $missing fields whose follow-up read failed
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(
        array $payment,
        ?array $pix = null,
        ?array $boleto = null,
        array $missing = [],
        ?Money $amount = null,
    ): Payment {
        $method = self::method(PaymentResponse::string($payment, 'billingType'));

        return new Payment(
            gateway: 'Asaas',
            id: PaymentResponse::id($payment, 'id') ?? '',
            method: $method,
            amount: $amount ?? PaymentResponse::reais($payment, 'value'),
            status: InvoiceStatusEnum::of(PaymentResponse::string($payment, 'status')),
            pixCopyPaste: $pix === null ? null : PaymentResponse::string($pix, 'payload'),
            boletoLine: $boleto === null ? null : PaymentResponse::string($boleto, 'identificationField'),
            boletoUrl: $method === Method::BOLETO ? PaymentResponse::string($payment, 'bankSlipUrl') : null,
            checkoutUrl: PaymentResponse::string($payment, 'invoiceUrl'),
            expiresAt: ($pix === null ? null : PaymentResponse::date($pix, 'expirationDate'))
                ?? PaymentResponse::date($payment, 'dueDate'),
            missing: $missing,
            payload: $payment,
        );
    }

    /**
     * the portable method of a `billingType`.
     *
     * `UNDEFINED` is the Asaas letting the payer choose on the invoice page,
     * so there is no method yet — null, not a guess.
     *
     * @param string|null $billingType
     * @return Method|null
     */
    public static function method(?string $billingType): ?Method
    {
        return match ($billingType) {
            'PIX'         => Method::PIX,
            'BOLETO'      => Method::BOLETO,
            'CREDIT_CARD' => Method::CREDIT_CARD,
            'DEBIT_CARD'  => Method::DEBIT_CARD,
            default       => null,
        };
    }
}
