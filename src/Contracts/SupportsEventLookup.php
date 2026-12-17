<?php

namespace PHPay\Contracts;

use PHPay\Exceptions\{ApiException, ValidationException};
use PHPay\Support\Payment;
use PHPay\Webhooks\Event;

/**
 * the gateway knows which charge an event is about, and how to fetch it.
 *
 * "look it up" is not one operation across the gateways, which is why it lives
 * here and not in the integration: the Mercado Pago `data.id` is the payment,
 * but only when the topic is a payment; the Efí Cobranças API sends a token to
 * exchange first; in Cielo the id can be a recurrence; in PagBank the event is
 * about a charge and the lookup is by order. A generic
 * `findPayment($event->resourceId)` would be right in some and silently wrong
 * in the others.
 *
 * like `SupportsRefunds`, it declares an operation, not a resource getter.
 */
interface SupportsEventLookup extends SupportsWebhookEvents, SupportsPaymentLookup
{
    /**
     * the current state of the charge this event is about, fetched from the
     * gateway.
     *
     * **`null` is an answer, not a failure**: the event is about something
     * the portable lookup does not reach — a refund in progress, a Mercado
     * Pago merchant order, a Cielo recurrence, a Pix received with no charge
     * behind it. A failed request raises, because this is a read and reading
     * again is safe.
     *
     * the lookup happens whether or not the event carried a state, for who
     * wants the current one; `inbound()` only asks when the event did not.
     *
     * @param Event $event an event this gateway parsed
     * @return Payment|null
     * @throws ApiException|ValidationException
     */
    public function lookupEvent(Event $event): ?Payment;
}
