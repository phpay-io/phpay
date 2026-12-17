<?php

namespace PHPay\Woovi\Requests;

use PHPay\Support\{Method, Money, Payment, PaymentResponse};
use PHPay\Woovi\Enums\ChargeStatusEnum;

/**
 * reads a Woovi charge into the portable shape.
 *
 * the answer is wrapped in `charge`, on creation and on lookup. The id is the
 * **correlationID** — the integrator's own id, which `charge/{id}` accepts
 * and which the webhooks key on — not the Woovi's internal one.
 *
 * `value` is in cents. `paymentLinkUrl` is the hosted page where the payer
 * can pay, so it is the `checkoutUrl`.
 *
 * @see https://api.woovi.com/api/openapi.json
 */
final class WooviPaymentRequest
{
    /**
     * @param array<mixed> $body the body of `api/v1/charge` or `api/v1/charge/{id}`
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $body, ?Money $amount = null): Payment
    {
        $charge = PaymentResponse::path($body, 'charge');
        $charge = is_array($charge) ? $charge : $body;
        $status = PaymentResponse::string($charge, 'status');

        return new Payment(
            gateway: 'Woovi',
            id: PaymentResponse::id($charge, 'correlationID') ?? '',
            method: Method::PIX,
            amount: $amount ?? PaymentResponse::centavos($charge, 'value'),
            status: $status === null ? null : ChargeStatusEnum::of($status),
            pixCopyPaste: PaymentResponse::string($charge, 'brCode'),
            checkoutUrl: PaymentResponse::string($charge, 'paymentLinkUrl'),
            expiresAt: PaymentResponse::date($charge, 'expiresDate'),
            payload: $body,
        );
    }
}
