<?php

namespace PHPay\Exceptions;

/**
 * thrown when a notification's signature does not match.
 *
 * `verify()` answers a mismatch with `false`, because there it is an answer.
 * `inbound()` cannot: it goes on to read and look up, and a forged
 * notification must not get that far. It is its own class so the endpoint
 * can tell "someone forged this" (answer 401, alert) from "the integration is
 * misconfigured" (a plain `ValidationException`, a bug to fix).
 */
final class SignatureMismatchException extends ValidationException
{
    /**
     * the signature of a notification from the given gateway did not match.
     *
     * @param string $gateway
     * @return self
     */
    public static function forGateway(string $gateway): self
    {
        return new self(
            "{$gateway}: a assinatura da notificação não confere. Nada foi lido nem consultado. "
            . 'Se a notificação é legítima, confira o segredo e se o corpo chegou cru, sem ser reserializado.',
            401
        );
    }
}
