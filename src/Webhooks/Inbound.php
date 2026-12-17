<?php

namespace PHPay\Webhooks;

use PHPay\Contracts\{SupportsEventLookup, SupportsWebhookEvents, SupportsWebhookSignature};
use PHPay\Exceptions\{ApiException, SignatureMismatchException, ValidationException};

/**
 * one entry for a notification: verify, read, then look up.
 *
 * before this, receiving was three calls stitched by hand — `verify()`,
 * `webhookEvents()`, and a lookup that differs per gateway — and the order
 * between them was up to whoever integrated. The order is the point:
 *
 * 1. **verify first, always.** A forged notification with any `resourceId`
 *    would otherwise spend lookups on the gateway; in Inter that is a token
 *    budget of five per minute.
 * 2. **read** the events, which is `webhookEvents()`.
 * 3. **look up** only what did not carry a state, and only once per
 *    notification when `SeenEvents` is given.
 *
 * **a gateway that does not sign does not pass in silence.** Efí and Inter
 * (mTLS), Cielo and Pagar.me send nothing to verify, and a verifier that
 * answers `true` for having nothing to check would be worse than none. There,
 * `receive()` refuses until the caller says why the origin is trusted:
 *
 * ```php
 * $phpay->inbound($corpo, $headers)->trustedBecause('mTLS no nginx')->receive();
 * ```
 *
 * it costs a line on purpose: it is the line where someone notices that the
 * endpoint accepts anything.
 *
 * mutable and fluent, like a Resource: built, configured, used once.
 */
final class Inbound
{
    /** @var string|null */
    private ?string $secret = null;

    /** @var string|null */
    private ?string $trust = null;

    /** @var array<mixed> */
    private array $query = [];

    /** @var SeenEvents|null */
    private ?SeenEvents $seen = null;

    /**
     * @param SupportsWebhookEvents $gateway the gateway that sent it
     * @param string $payload the raw body, exactly as it arrived
     * @param array<mixed> $headers the request headers, in any usual shape
     */
    public function __construct(
        private readonly SupportsWebhookEvents $gateway,
        private readonly string $payload,
        private readonly array $headers = [],
    ) {
    }

    /**
     * secret the webhook was registered with, for a gateway that signs.
     *
     * @param string $secret
     * @return Inbound
     */
    public function withSecret(#[\SensitiveParameter] string $secret): Inbound
    {
        $this->secret = $secret;

        return $this;
    }

    /**
     * the query string of the notification.
     *
     * Mercado Pago signs the `data.id` of the query, not of the body. Without
     * it the body's `data.id` is used, which is the same value for a payment;
     * if it ever differs, the signature fails — it never passes by mistake.
     * PHP turns `data.id` into `data_id` in `$_GET`, and both are read.
     *
     * @param array<mixed> $query
     * @return Inbound
     */
    public function withQuery(array $query): Inbound
    {
        $this->query = $query;

        return $this;
    }

    /**
     * why the origin is trusted, for a gateway that does not sign.
     *
     * the reason is not checked — the library cannot see your nginx — but it
     * has to be said. Refused for a gateway that signs: there the signature
     * is the check, and skipping it is the mistake this entry exists to
     * prevent.
     *
     * @param string $reason e.g. 'mTLS no nginx', 'IP do gateway na allowlist'
     * @return Inbound
     */
    public function trustedBecause(string $reason): Inbound
    {
        $this->trust = trim($reason);

        return $this;
    }

    /**
     * where the notifications already handled are kept.
     *
     * without it nothing is deduplicated. With it, a notification whose
     * `Event::key()` was seen comes back marked `duplicate` and is not looked
     * up. Events with no key — Woovi, PagBank and Cielo send no notification
     * id — are never marked.
     *
     * @param SeenEvents $seen
     * @return Inbound
     */
    public function dedupeWith(SeenEvents $seen): Inbound
    {
        $this->seen = $seen;

        return $this;
    }

    /**
     * verify, read and look up.
     *
     * a list, like `webhookEvents()`: one notification can carry several
     * payments. A failed lookup raises: it is a read, and answering the
     * gateway with an error makes it resend.
     *
     * @return array<int, Received>
     * @throws SignatureMismatchException when the signature does not match
     * @throws ValidationException when the trust was not configured, or the body is not a notification
     * @throws ApiException when a lookup fails
     */
    public function receive(): array
    {
        $this->authenticate();

        $received = [];

        foreach ($this->gateway->webhookEvents($this->payload) as $event) {
            $key       = $event->key();
            $duplicate = $this->seen !== null && $key !== null && $this->seen->has($key);

            $payment = null;

            if (!$duplicate && $event->requiresLookup() && $this->gateway instanceof SupportsEventLookup) {
                $payment = $this->gateway->lookupEvent($event);
            }

            $received[] = new Received($event, $payment, $duplicate);
        }

        return $received;
    }

    /**
     * receive, and hand each new event to the handler.
     *
     * duplicates are skipped. A notification is remembered only **after** the
     * handler returns: if the handler throws, the exception goes up, the
     * endpoint answers an error, and the gateway's resend is processed instead
     * of being taken for a duplicate.
     *
     * @param callable(Received): mixed $handler
     * @return array<int, Received> everything received, duplicates included
     * @throws SignatureMismatchException|ValidationException|ApiException
     */
    public function handle(callable $handler): array
    {
        $received = $this->receive();

        foreach ($received as $item) {
            if ($item->duplicate) {
                continue;
            }

            $handler($item);

            $key = $item->event->key();

            if ($this->seen !== null && $key !== null) {
                $this->seen->remember($key);
            }
        }

        return $received;
    }

    /**
     * prove the origin, or refuse.
     *
     * @return void
     * @throws SignatureMismatchException|ValidationException
     */
    private function authenticate(): void
    {
        $name = $this->gateway->name();

        if (!$this->gateway instanceof SupportsWebhookSignature) {
            if ($this->secret !== null) {
                throw ValidationException::make($name, self::messages()->noScheme);
            }

            if ($this->trust === null || $this->trust === '') {
                throw ValidationException::make($name, self::messages()->untrusted);
            }

            return;
        }

        if ($this->trust !== null) {
            throw ValidationException::make($name, self::messages()->signs);
        }

        if ($this->secret === null) {
            throw ValidationException::make($name, self::messages()->secret);
        }

        $verifier = $this->gateway->webhookSignature();

        if (!$verifier instanceof VerifiesSignature) {
            throw ValidationException::make($name, sprintf(self::messages()->contract, VerifiesSignature::class));
        }

        $verifier->setSecret($this->secret)->setPayload($this->payload)->setHeaders($this->headers);

        if (method_exists($verifier, 'setDataId')) {
            $verifier->setDataId($this->dataId());
        }

        if (!$verifier->verify()) {
            throw SignatureMismatchException::forGateway($name);
        }
    }

    /**
     * the data.id Mercado Pago signs: the query's, or the body's.
     *
     * @return string|null
     */
    private function dataId(): ?string
    {
        $query = EventRequest::id($this->query['data.id'] ?? $this->query['data_id'] ?? null);

        if ($query !== null) {
            return $query;
        }

        $body = json_decode($this->payload, true);
        $data = is_array($body) && is_array($body['data'] ?? null) ? $body['data'] : [];

        return EventRequest::id($data['id'] ?? null);
    }

    /**
     * messages of this entry.
     *
     * @return object{untrusted: string, noScheme: string, signs: string, secret: string, contract: string}
     */
    public static function messages(): object
    {
        return (object) [
            'untrusted' => 'Este gateway não assina as notificações, então nada prova que esta veio dele. '
                . 'Diga como a origem é confiável com trustedBecause() — mTLS no proxy, allowlist de IP — antes de receber.',
            'noScheme' => 'Este gateway não assina as notificações, e não há segredo para conferir. '
                . 'Use trustedBecause() para dizer como a origem é confiável.',
            'signs' => 'Este gateway assina as notificações, e a assinatura é a verificação. '
                . 'Use withSecret() em vez de trustedBecause().',
            'secret'   => 'Informe com withSecret() o segredo com que o webhook foi cadastrado.',
            'contract' => 'O verificador de assinatura deste gateway não cumpre %s.',
        ];
    }
}
