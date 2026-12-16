<?php

namespace PHPay\PagBank\Requests;

use PHPay\PagBank\Enums\ChargeStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads a PagBank order into the portable shape.
 *
 * the id is the order's (`ORDE_…`), the one `find()` takes. **The order has
 * no state of its own** — only its charges do — and a Pix order comes back
 * with `charges: []` until it is paid. So a Pix order just created has a null
 * status here: the response carries none, and reading "pending" into it
 * would be inferring a state the gateway did not send.
 *
 * the billet PDF is not found by `rel`: the three links of a billet are all
 * `SELF`, told apart only by `media`.
 *
 * @see https://developer.pagbank.com.br/reference/criar-pedido
 * @see https://developer.pagbank.com.br/reference/objeto-order
 */
final class PagBankPaymentRequest
{
    /**
     * @param array<mixed> $order the body of `orders` or `orders/{id}`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $order, ?Money $amount = null): Payment
    {
        $charge = PaymentResponse::path($order, 'charges.0');
        $charge = is_array($charge) ? $charge : [];
        $qrCode = PaymentResponse::path($order, 'qr_codes.0');
        $qrCode = is_array($qrCode) ? $qrCode : [];
        $status = PaymentResponse::string($charge, 'status');
        $method = self::method(PaymentResponse::string($charge, 'payment_method.type'))
            ?? ($qrCode !== [] ? Method::PIX : null);

        return new Payment(
            gateway: 'PagBank',
            id: PaymentResponse::id($order, 'id') ?? '',
            method: $method,
            amount: $amount
                ?? PaymentResponse::centavos($charge, 'amount.value')
                ?? PaymentResponse::centavos($qrCode, 'amount.value'),
            status: $status === null ? null : ChargeStatusEnum::of($status),
            pixCopyPaste: PaymentResponse::string($qrCode, 'text'),
            boletoLine: PaymentResponse::string($charge, 'payment_method.boleto.formatted_barcode'),
            boletoUrl: self::pdf($charge),
            expiresAt: PaymentResponse::date($qrCode, 'expiration_date')
                ?? PaymentResponse::date($charge, 'payment_method.boleto.due_date'),
            payload: $order,
        );
    }

    /**
     * @param string|null $type
     * @return Method|null
     */
    private static function method(?string $type): ?Method
    {
        return match ($type) {
            'PIX'         => Method::PIX,
            'BOLETO'      => Method::BOLETO,
            'CREDIT_CARD' => Method::CREDIT_CARD,
            'DEBIT_CARD'  => Method::DEBIT_CARD,
            default       => null,
        };
    }

    /**
     * the link of the charge whose media is a PDF.
     *
     * @param array<mixed> $charge
     * @return string|null
     */
    private static function pdf(array $charge): ?string
    {
        $links = PaymentResponse::path($charge, 'links');

        foreach (is_array($links) ? $links : [] as $link) {
            if (is_array($link) && ($link['media'] ?? null) === 'application/pdf') {
                return PaymentResponse::string($link, 'href');
            }
        }

        return null;
    }
}
