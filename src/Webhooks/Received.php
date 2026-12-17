<?php

namespace PHPay\Webhooks;

use PHPay\Support\{Payment, PaymentStatus};

/**
 * one event of a verified notification, with its state.
 *
 * immutable, like `Event` and `Payment`.
 */
final class Received
{
    /**
     * @param Event $event what the gateway said
     * @param Payment|null $payment the charge as the gateway answered a
     *                              lookup — only when the event did not carry
     *                              a state and the lookup reached a charge
     * @param bool $duplicate whether `SeenEvents` already had this
     *                        notification; duplicates are never looked up
     */
    public function __construct(
        public readonly Event $event,
        public readonly ?Payment $payment = null,
        public readonly bool $duplicate = false,
    ) {
    }

    /**
     * the state of the charge, wherever it came from.
     *
     * the lookup when one was made, the notification otherwise. **`null`
     * means nobody knows yet**: the event carried no state and the lookup
     * could not reach a charge — a refund in progress, a Mercado Pago merchant
     * order. Treat it as "not paid", never as "paid".
     *
     * @return PaymentStatus|null
     */
    public function status(): ?PaymentStatus
    {
        return $this->payment !== null ? $this->payment->status : $this->event->status;
    }

    /**
     * whether the state is known, from the notification or from a lookup.
     *
     * @return bool
     */
    public function isResolved(): bool
    {
        return $this->status() !== null;
    }
}
