<?php

namespace PHPay\Support;

use Closure;
use DateTimeImmutable;
use Exception;
use PHPay\Exceptions\PHPayException;

/**
 * reading a gateway response into a `Payment`, without ever throwing.
 *
 * the mapping of each gateway lives in its own `*PaymentRequest`, next to the
 * `fromIntent()` that built the request. What they share is here, and all of
 * it has one rule: **a field that does not read is dropped, never raised.**
 * By the time a response is being read the charge already exists, and an
 * exception at this point would read as a failed charge — see
 * `Payment::isComplete()`.
 */
final class PaymentResponse
{
    /**
     * a value by dotted path.
     *
     * @param array<mixed> $data
     * @param string $path
     * @param mixed $default
     * @return mixed
     */
    public static function path(array $data, string $path, mixed $default = null): mixed
    {
        $value = $data;

        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * a non-empty string by dotted path.
     *
     * @param array<mixed> $data
     * @param string $path
     * @return string|null
     */
    public static function string(array $data, string $path): ?string
    {
        $value = self::path($data, $path);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * an id by dotted path, whatever scalar the gateway sent.
     *
     * Mercado Pago sends its payment id as a number, the Efí its charge id too.
     *
     * @param array<mixed> $data
     * @param string $path
     * @return string|null
     */
    public static function id(array $data, string $path): ?string
    {
        $value = self::path($data, $path);

        if (is_int($value)) {
            return (string) $value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * an amount in cents by dotted path.
     *
     * @param array<mixed> $data
     * @param string $path
     * @return Money|null
     */
    public static function centavos(array $data, string $path): ?Money
    {
        $value = self::path($data, $path);

        if (!is_int($value)) {
            return null;
        }

        try {
            return Money::centavos($value);
        } catch (PHPayException) {
            return null;
        }
    }

    /**
     * an amount in reais by dotted path, as a number or a decimal string.
     *
     * @param array<mixed> $data
     * @param string $path
     * @return Money|null
     */
    public static function reais(array $data, string $path): ?Money
    {
        $value = self::path($data, $path);

        if (!is_int($value) && !is_float($value) && !is_string($value)) {
            return null;
        }

        try {
            return Money::reais($value);
        } catch (PHPayException) {
            return null;
        }
    }

    /**
     * a date by dotted path, when it parses.
     *
     * @param array<mixed> $data
     * @param string $path
     * @return DateTimeImmutable|null
     */
    public static function date(array $data, string $path): ?DateTimeImmutable
    {
        $value = self::path($data, $path);

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * a follow-up read after the charge was created, or null when it fails.
     *
     * the one place where an exception of the library is swallowed on purpose,
     * and only here: the write already succeeded, and the caller learns about
     * the gap through `Payment::$missing` instead of an exception that would
     * read as a charge that never happened.
     *
     * @param Closure(): array<mixed> $read
     * @return array<mixed>|null
     */
    public static function followUp(Closure $read): ?array
    {
        try {
            return $read();
        } catch (PHPayException) {
            return null;
        }
    }
}
