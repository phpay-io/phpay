<?php

namespace PHPay\PagarMe;

use GuzzleHttp\Client;
use PHPay\Exceptions\{ApiException, ValidationException};
use PHPay\Http\MasksCredentials;
use PHPay\PagarMe\Interface\PagarMeGatewayInterface;
use PHPay\PagarMe\Requests\{PagarMeCustomerRequest, PagarMeOrderRequest, PagarMePaymentRequest, PagarMeWebhookEventRequest};
use PHPay\PagarMe\Resources\Charge\Charge;
use PHPay\PagarMe\Resources\Customer\Customer;
use PHPay\PagarMe\Resources\Subscription\Subscription;
use PHPay\PagarMe\Resources\WebhookDelivery\WebhookDelivery;
use PHPay\Support\{ChargeIntent, Customer as CustomerData, Method, Money, Payment};
use PHPay\Webhooks\{Event, EventRequest};

class PagarMeGateway implements PagarMeGatewayInterface
{
    /**
     * keeps the credentials out of dumps
     */
    use MasksCredentials;

    /**
     * prefix that marks a test secret key
     */
    public const TEST_KEY_PREFIX = 'sk_test_';

    /**
     * construct
     *
     * there is no $sandbox flag: Pagar.me serves test and production from the
     * same host, and the secret key decides which one answers.
     *
     * @param string $secretKey
     * @param Client|null $client injected http client, mainly for tests
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $secretKey,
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
        return 'Pagar.me';
    }

    /**
     * whether the credential in use is a test credential.
     *
     * @return bool
     */
    public function isSandbox(): bool
    {
        return str_starts_with($this->secretKey, self::TEST_KEY_PREFIX);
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
            $customer = PagarMeCustomerRequest::fromCustomer($customer);
        }

        return new Customer($this->secretKey, $customer, $this->client);
    }

    /**
     * charge
     *
     * @return Charge
     */
    public function charge(): Charge
    {
        return new Charge($this->secretKey, $this->client);
    }

    /**
     * refund a received payment, fully or in part.
     *
     * the capability's operation, delegated to the charge resource that owns
     * the endpoint.
     *
     * @param string $id
     * @param Money|int|null $amount null refunds the full value
     * @return array<mixed>
     * @throws ApiException
     */
    /**
     * the payment methods createCharge() accepts here.
     *
     * the card is absent: the Pagar.me takes it encrypted or tokenized, and
     * neither is modelled on the charge today.
     *
     * @return array<int, Method>
     */
    public function supportedMethods(): array
    {
        return [Method::PIX, Method::BOLETO];
    }

    /**
     * create a charge from a portable description.
     *
     * the Pagar.me has no amount on the order either: it is the sum of
     * `items`, and the payment method rides in `payments[]`.
     *
     * @param ChargeIntent $intent
     * @return array<mixed>
     * @throws ValidationException|ApiException
     */
    public function createCharge(ChargeIntent $intent): array
    {
        $intent->ensureSupportedBy('Pagar.me', $this->supportedMethods());

        $charge = $this->charge()->setOrder(PagarMeOrderRequest::fromIntent($intent));

        foreach ($intent->itemsOrOne() as $item) {
            $charge->addItem($item->name, $item->unitAmount, $item->quantity);
        }

        if ($intent->customer !== null) {
            $charge->setCustomer($intent->customer);
        }

        if ($intent->method === Method::BOLETO) {
            $charge->setBoleto($intent->dueDate);
        } else {
            $charge->setPix();
        }

        return $charge->create();
    }

    public function refund(string $id, Money|int|null $amount = null): array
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
        return new Subscription($this->secretKey, $this->client);
    }

    /**
     * read the webhook events already delivered by the gateway.
     *
     * @return WebhookDelivery
     */
    public function webhookDeliveries(): WebhookDelivery
    {
        return new WebhookDelivery($this->secretKey, $this->client);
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
        return PagarMeWebhookEventRequest::parse($payload);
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
        return PagarMePaymentRequest::fromResponse($this->createCharge($intent), $intent->amount);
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
        return PagarMePaymentRequest::fromResponse($this->charge()->find($id));
    }

    /**
     * the order a Pagar.me event is about.
     *
     * `findPayment()` reads the **order**. On `order.*` the `data` is the
     * order; on `charge.*` it is a charge, and the order is `data.order.id`.
     * Other resources — a chargeback, a recipient — answer null.
     *
     * @param Event $event
     * @return Payment|null
     * @throws ApiException|ValidationException
     */
    public function lookupEvent(Event $event): ?Payment
    {
        $type = $event->rawType ?? '';

        $id = match (true) {
            str_starts_with($type, 'order.')  => EventRequest::id($event->get('data.id')),
            str_starts_with($type, 'charge.') => EventRequest::id($event->get('data.order.id')),
            default                           => null,
        };

        return $id === null ? null : $this->findPayment($id);
    }
}
