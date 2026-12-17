<?php

namespace PHPay\Inter\Requests;

use DateTimeImmutable;
use PHPay\Inter\Enums\PixChargeStatusEnum;
use PHPay\Support\{Method, Money, Payment, PaymentResponse};

/**
 * reads an Inter Pix charge into the portable shape.
 *
 * the BACEN schema, close to literal: `txid`, `status`, `valor.original` in
 * reais as a string, and the copy-and-paste code on the charge itself.
 *
 * **the expiry is one of two exclusive shapes.** An immediate charge (`cob`)
 * expires `calendario.expiracao` seconds after `calendario.criacao`; a charge
 * with a due date (`cobv`) has `calendario.dataDeVencimento` and no
 * `expiracao` at all. Whichever came is read.
 *
 * @see https://developers.inter.co/references/pix
 */
final class InterPaymentRequest
{
    /**
     * @param array<mixed> $charge the body of `cob`/`cobv`, created or found
     * @param Money|null $amount authoritative amount, when the caller knows it
     * @return Payment
     */
    public static function fromResponse(array $charge, ?Money $amount = null): Payment
    {
        $status = PaymentResponse::string($charge, 'status');

        return new Payment(
            gateway: 'Inter',
            id: PaymentResponse::id($charge, 'txid') ?? '',
            method: Method::PIX,
            amount: $amount ?? PaymentResponse::reais($charge, 'valor.original'),
            status: $status === null ? null : PixChargeStatusEnum::of($status),
            pixCopyPaste: PaymentResponse::string($charge, 'pixCopiaECola'),
            expiresAt: PaymentResponse::date($charge, 'calendario.dataDeVencimento') ?? self::expiry($charge),
            payload: $charge,
        );
    }

    /**
     * when an immediate charge stops being payable.
     *
     * @param array<mixed> $charge
     * @return DateTimeImmutable|null
     */
    private static function expiry(array $charge): ?DateTimeImmutable
    {
        $created = PaymentResponse::date($charge, 'calendario.criacao');
        $seconds = PaymentResponse::path($charge, 'calendario.expiracao');

        if ($created === null || !is_int($seconds)) {
            return null;
        }

        return $created->modify(sprintf('+%d seconds', $seconds)) ?: null;
    }
}
