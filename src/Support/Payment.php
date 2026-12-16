<?php

namespace PHPay\Support;

use DateTimeImmutable;

/**
 * a charge as the gateway reported it, in one shape for all ten.
 *
 * `ChargeIntent` made the request portable; this is the other half. The same
 * Pix copy-and-paste code lives at six different paths across the gateways —
 * `payload`, `charge.brCode`, `qr_codes[0].text`,
 * `charges[0].last_transaction.qr_code`, `pixCopiaECola`,
 * `point_of_interaction.transaction_data.qr_code` — and whoever switches
 * gateways should not have to rewrite every read.
 *
 * immutable, like `Event`, `Money` and `Customer`. The decoded response is
 * carried untouched in `payload`, because the translation covers what every
 * gateway shares and nothing more.
 *
 * **a field is null when the gateway did not send it**, never a guess. A
 * missing status is not `PaymentStatus::PENDING`, for the same reason a
 * webhook without a status is not `PaymentStatus::UNKNOWN`.
 *
 * the QR Code image is deliberately absent: half the gateways send a URL,
 * the other half a base64 PNG, and one sends neither. The copy-and-paste code
 * is the payment — any QR encoder renders it — and the image each gateway
 * sends is still in `payload`.
 */
final class Payment
{
    /**
     * @param string $gateway name of the gateway that holds the charge
     * @param string $id the identifier `findPayment()` accepts on that gateway
     * @param Method|null $method how it is paid, when the gateway says
     * @param Money|null $amount the amount charged
     * @param PaymentStatus|null $status null when the response carried no state
     * @param string|null $pixCopyPaste the EMV "copia e cola" code of a Pix
     * @param string|null $boletoLine the digitable line of a billet
     * @param string|null $boletoUrl where the billet is printed (PDF or page)
     * @param string|null $checkoutUrl a hosted page where the payer pays
     * @param DateTimeImmutable|null $expiresAt when it stops being payable, or
     *                                          the due date of a billet
     * @param array<int, string> $missing fields a follow-up read should have
     *                                    filled and could not — see isComplete()
     * @param array<mixed> $payload the decoded response, untouched
     */
    public function __construct(
        public readonly string $gateway,
        public readonly string $id,
        public readonly ?Method $method = null,
        public readonly ?Money $amount = null,
        public readonly ?PaymentStatus $status = null,
        public readonly ?string $pixCopyPaste = null,
        public readonly ?string $boletoLine = null,
        public readonly ?string $boletoUrl = null,
        public readonly ?string $checkoutUrl = null,
        public readonly ?DateTimeImmutable $expiresAt = null,
        public readonly array $missing = [],
        public readonly array $payload = [],
    ) {
    }

    /**
     * whether every follow-up read that builds this payment succeeded.
     *
     * **`false` is not a failure, and the charge exists.** Some gateways do not
     * return the payable data on creation — the Asaas hands the Pix code and
     * the billet line out on separate endpoints — so building the payment takes
     * a read after the write. If that read fails, throwing would make the
     * caller believe the charge failed and create another one: the double
     * charge the retry policy exists to prevent, coming in through a different
     * door. So the write's success is returned, and what is missing says so:
     *
     * ```php
     * if (!$pagamento->isComplete()) {
     *     $pagamento = $phpay->findPayment($pagamento->id); // a read, safe to repeat
     * }
     * ```
     *
     * @return bool
     */
    public function isComplete(): bool
    {
        return $this->missing === [];
    }

    /**
     * a field of the raw response, by dotted path.
     *
     * for what the envelope leaves out — the `nossoNumero` of an Asaas billet,
     * the `qr_code_base64` of a Mercado Pago Pix:
     *
     * ```php
     * $pagamento->get('point_of_interaction.transaction_data.qr_code_base64');
     * ```
     *
     * @param string $path dotted path into the payload
     * @param mixed $default returned when the path does not exist
     * @return mixed
     */
    public function get(string $path, mixed $default = null): mixed
    {
        return PaymentResponse::path($this->payload, $path, $default);
    }
}
