<?php

namespace PHPay\Woovi;

use GuzzleHttp\Client;
use PHPay\Exceptions\{ApiException, ValidationException};
use PHPay\Http\MasksCredentials;
use PHPay\Support\{ChargeIntent, Customer as CustomerData, Method, Money, Payment};
use PHPay\Webhooks\{Event, EventRequest};
use PHPay\Woovi\Interface\WooviGatewayInterface;
use PHPay\Woovi\Requests\{WooviChargeRequest, WooviCustomerRequest, WooviPaymentRequest, WooviWebhookEventRequest};
use PHPay\Woovi\Resources\Charge\Charge;
use PHPay\Woovi\Resources\Customer\Customer;
use PHPay\Woovi\Resources\Pix\Pix;
use PHPay\Woovi\Resources\Subscription\Subscription;
use PHPay\Woovi\Resources\Webhook\Webhook;
use PHPay\Woovi\Resources\WebhookSignature\WebhookSignature;

class WooviGateway implements WooviGatewayInterface
{
    /**
     * keeps the credentials out of dumps
     */
    use MasksCredentials;

    /**
     * construct
     *
     * @param string $appId the AppID, sent raw in Authorization
     * @param bool $sandbox
     * @param Client|null $client injected http client, mainly for tests
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $appId,
        private bool $sandbox = true,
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
        return 'Woovi';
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
            $customer = WooviCustomerRequest::fromCustomer($customer);
        }

        return new Customer($this->appId, $customer, $this->sandbox, $this->client);
    }

    /**
     * charge
     *
     * @return Charge
     */
    public function charge(): Charge
    {
        return new Charge($this->appId, $this->sandbox, $this->client);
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
     * the Woovi only does Pix, so there is nothing else to list.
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
     * the amount goes to create(), not to the body: it is the Woovi's own
     * shape, and the one place in the library where a gateway takes the
     * value as an argument.
     *
     * @param ChargeIntent $intent
     * @return array<mixed>
     * @throws ValidationException|ApiException
     */
    public function createCharge(ChargeIntent $intent): array
    {
        $intent->ensureSupportedBy('Woovi', $this->supportedMethods());

        $charge = $this->charge()->setCharge(WooviChargeRequest::fromIntent($intent));

        if ($intent->customer !== null) {
            $charge->setCustomer($intent->customer);
        }

        return $charge->create($intent->amount);
    }

    public function refund(string $id, Money|int|null $amount = null): array
    {
        return $this->charge()->refund($id, $amount);
    }

    /**
     * webhook
     *
     * @param array<mixed> $webhook
     * @return Webhook
     */
    public function webhook(array $webhook = []): Webhook
    {
        return new Webhook($this->appId, $webhook, $this->sandbox, $this->client);
    }

    /**
     * pix
     *
     * @return Pix
     */
    public function pix(): Pix
    {
        return new Pix($this->appId, $this->sandbox, $this->client);
    }

    /**
     * subscription
     *
     * @return Subscription
     */
    public function subscription(): Subscription
    {
        return new Subscription($this->appId, $this->sandbox, $this->client);
    }

    /**
     * webhook signature
     *
     * @return WebhookSignature
     */
    public function webhookSignature(): WebhookSignature
    {
        return new WebhookSignature($this->appId, $this->sandbox, $this->client);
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
        return WooviWebhookEventRequest::parse($payload);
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
        return WooviPaymentRequest::fromResponse($this->createCharge($intent), $intent->amount);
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
        return WooviPaymentRequest::fromResponse($this->charge()->find($id));
    }

    /**
     * the charge a Woovi event is about, by its correlationID.
     *
     * the notification carries the charge whole, so this is for who wants the
     * current state. A Pix received with no charge behind it has no
     * `charge.correlationID` and answers null.
     *
     * @param Event $event
     * @return Payment|null
     * @throws ApiException|ValidationException
     */
    public function lookupEvent(Event $event): ?Payment
    {
        $id = EventRequest::id($event->get('charge.correlationID'));

        return $id === null ? null : $this->findPayment($id);
    }
}
