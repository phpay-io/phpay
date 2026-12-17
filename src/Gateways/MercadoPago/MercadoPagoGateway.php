<?php

namespace PHPay\MercadoPago;

use GuzzleHttp\Client;
use PHPay\Exceptions\{ApiException, ValidationException};
use PHPay\Http\MasksCredentials;
use PHPay\MercadoPago\Interface\MercadoPagoGatewayInterface;
use PHPay\MercadoPago\Requests\{MercadoPagoChargeRequest, MercadoPagoCustomerRequest, MercadoPagoPaymentRequest, MercadoPagoWebhookEventRequest};
use PHPay\MercadoPago\Resources\Charge\Charge;
use PHPay\MercadoPago\Resources\Customer\Customer;
use PHPay\MercadoPago\Resources\Subscription\Subscription;
use PHPay\MercadoPago\Resources\WebhookSignature\WebhookSignature;
use PHPay\Support\{ChargeIntent, Customer as CustomerData, Method, Money, Payment};
use PHPay\Webhooks\{Event, EventRequest};

class MercadoPagoGateway implements MercadoPagoGatewayInterface
{
    /**
     * keeps the credentials out of dumps
     */
    use MasksCredentials;

    /**
     * prefix that marks a test credential
     */
    public const TEST_TOKEN_PREFIX = 'TEST-';

    /**
     * construct
     *
     * there is no $sandbox flag: Mercado Pago has a single host and the
     * environment is decided by the access token, which is prefixed with
     * "TEST-" for test credentials.
     *
     * @param string $accessToken
     * @param Client|null $client injected http client, mainly for tests
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $accessToken,
        private ?Client $client = null,
    ) {
    }

    /**
     * gateway name
     *
     * @return string
     */
    public function name(): string
    {
        return 'Mercado Pago';
    }

    /**
     * whether the credential in use is a test credential.
     *
     * @return bool
     */
    public function isSandbox(): bool
    {
        return str_starts_with($this->accessToken, self::TEST_TOKEN_PREFIX);
    }

    /**
     * customer
     *
     * @param array<mixed> $customer
     * @return Customer
     */
    public function customer(CustomerData|array $customer = []): Customer
    {
        if ($customer instanceof CustomerData) {
            $customer = MercadoPagoCustomerRequest::fromCustomer($customer);
        }

        return new Customer($this->accessToken, $customer, $this->client);
    }

    /**
     * charge
     *
     * @return Charge
     */
    public function charge(): Charge
    {
        return new Charge($this->accessToken, $this->client);
    }

    /**
     * refund a received payment, fully or in part.
     *
     * the capability's operation, delegated to the charge resource that owns
     * the endpoint.
     *
     * @param string $id
     * @param Money|int|float|null $amount null refunds the full value
     * @return array<mixed>
     * @throws ApiException
     */
    /**
     * the payment methods createCharge() accepts here.
     *
     * the Mercado Pago also sells billets and card through `setCharge()`;
     * they are absent because the portable path cannot build them yet.
     *
     * @return array<int, Method>
     */
    public function supportedMethods(): array
    {
        return [Method::PIX];
    }

    /**
     * create a charge from a portable description.
     *
     * @param ChargeIntent $intent
     * @return array<mixed>
     * @throws ValidationException|ApiException
     */
    public function createCharge(ChargeIntent $intent): array
    {
        $intent->ensureSupportedBy('Mercado Pago', $this->supportedMethods());

        $charge = $this->charge()
            ->setCharge(MercadoPagoChargeRequest::fromIntent($intent))
            ->setAmount($intent->amount);

        if ($intent->customer !== null) {
            $charge->setPayer($intent->customer);
        }

        return $charge->create();
    }

    public function refund(string $id, Money|int|float|null $amount = null): array
    {
        return $this->charge()->refund($id, $amount);
    }

    /**
     * subscription
     *
     * @return Subscription
     */
    public function subscription(): Subscription
    {
        return new Subscription($this->accessToken, $this->client);
    }

    /**
     * webhook signature
     *
     * @return WebhookSignature
     */
    public function webhookSignature(): WebhookSignature
    {
        return new WebhookSignature();
    }

    /**
     * read a webhook notification into events.
     *
     * returns a list, never a single event — see SupportsWebhookEvents.
     * Verify the signature first, with the raw body.
     *
     * @param string|array<mixed> $payload the raw body, or it already decoded
     * @return array<int, Event>
     * @throws ValidationException
     */
    public function webhookEvents(string|array $payload): array
    {
        return MercadoPagoWebhookEventRequest::parse($payload);
    }

    /**
     * create a charge from a portable description, and read it back.
     *
     * @param ChargeIntent $intent
     * @return Payment
     * @throws ValidationException|ApiException
     */
    public function createPayment(ChargeIntent $intent): Payment
    {
        return MercadoPagoPaymentRequest::fromResponse($this->createCharge($intent), $intent->amount);
    }

    /**
     * one payment, in the portable shape.
     *
     * @param string $id the `Payment::$id` this gateway returned
     * @return Payment
     * @throws ApiException
     */
    public function findPayment(string $id): Payment
    {
        return MercadoPagoPaymentRequest::fromResponse($this->charge()->find($id));
    }

    /**
     * the payment a Mercado Pago event is about.
     *
     * `data.id` is a payment only when the topic is: Mercado Pago notifies
     * merchant orders, subscriptions and chargebacks through the same
     * endpoint, with an id `v1/payments` does not know. Those answer null.
     *
     * @param Event $event
     * @return Payment|null
     * @throws ApiException|ValidationException
     */
    public function lookupEvent(Event $event): ?Payment
    {
        $payment = $event->get('type') === 'payment'
            || str_starts_with($event->rawType ?? '', 'payment.');

        $id = $payment ? EventRequest::id($event->get('data.id')) : null;

        return $id === null ? null : $this->findPayment($id);
    }
}
