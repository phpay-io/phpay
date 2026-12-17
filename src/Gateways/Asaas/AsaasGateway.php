<?php

namespace PHPay\Asaas;

use GuzzleHttp\Client;
use PHPay\Asaas\Enums\InvoiceStatusEnum;
use PHPay\Asaas\Interface\AsaasGatewayInterface;
use PHPay\Asaas\Requests\{AsaasChargeRequest, AsaasCustomerRequest, AsaasPaymentRequest, AsaasWebhookEventRequest};
use PHPay\Asaas\Resources\Charge\Charge;
use PHPay\Asaas\Resources\Customer\Customer;
use PHPay\Asaas\Resources\Pix\Pix;
use PHPay\Asaas\Resources\Subscription\Subscription;
use PHPay\Asaas\Resources\Webhook\Webhook;
use PHPay\Asaas\Resources\WebhookSignature\WebhookSignature;
use PHPay\Exceptions\{ApiException, ValidationException};
use PHPay\Http\MasksCredentials;
use PHPay\Support\{ChargeIntent, Customer as CustomerData, Method, Money, Payment, PaymentResponse};
use PHPay\Webhooks\{Event, EventRequest};

class AsaasGateway implements AsaasGatewayInterface
{
    /**
     * keeps the credentials out of dumps
     */
    use MasksCredentials;

    /**
     * construct
     *
     * @param string $token
     * @param bool $sandbox
     * @param Client|null $client injected http client, mainly for tests
     */
    public function __construct(
        #[\SensitiveParameter]
        private string $token,
        private bool $sandbox = true,
        private ?Client $client = null
    ) {
    }

    /**
     * gateway name
     *
     * @return string
     */
    public function name(): string
    {
        return 'Asaas';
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
            $customer = AsaasCustomerRequest::fromCustomer($customer);
        }

        return new Customer($this->token, $customer, $this->sandbox, $this->client);
    }

    /**
     * charge
     *
     * @return Charge
     */
    public function charge(): Charge
    {
        return new Charge($this->token, $this->sandbox, $this->client);
    }

    /**
     * refund a received payment, fully or in part.
     *
     * the capability's operation, delegated to the charge resource that owns
     * the endpoint.
     *
     * @param string $id
     * @param Money|int|float|null $amount null refunds the full value; reais
     *                                     here, as everywhere in this gateway
     * @return array<mixed>
     * @throws ApiException
     */
    public function refund(string $id, Money|int|float|null $amount = null): array
    {
        return $this->charge()->refund($id, $amount);
    }

    /**
     * the payment methods createCharge() accepts here.
     *
     * the card is absent: the Asaas takes it as `creditCard` plus
     * `creditCardHolderInfo`, or as a `creditCardToken`, and neither is
     * modelled on the charge today — only on the subscription. Declaring a
     * method this call would refuse is the same mistake as declaring a
     * capability and throwing from inside it.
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
     * @param ChargeIntent $intent
     * @return array<mixed>
     * @throws ValidationException|ApiException
     */
    public function createCharge(ChargeIntent $intent): array
    {
        $intent->ensureSupportedBy('Asaas', $this->supportedMethods());

        $charge = $this->charge()->setCharge(AsaasChargeRequest::fromIntent($intent));

        if ($intent->customer !== null) {
            $charge->setCustomer($intent->customer);
        }

        return $charge->create();
    }

    /**
     * create a charge from a portable description, and read it back.
     *
     * the Asaas does not return the payable data on creation: the Pix code
     * and the billet line come from their own endpoints, read right after.
     * Those reads failing does **not** throw — the charge already exists, and
     * an exception here would read as one that does not. See
     * `Payment::isComplete()`.
     *
     * @param ChargeIntent $intent
     * @return Payment
     * @throws ValidationException|ApiException
     */
    public function createPayment(ChargeIntent $intent): Payment
    {
        return $this->payment($this->createCharge($intent), $intent->amount);
    }

    /**
     * one payment, in the portable shape.
     *
     * @param string $id
     * @return Payment
     * @throws ApiException
     */
    public function findPayment(string $id): Payment
    {
        return $this->payment($this->charge()->find($id));
    }

    /**
     * the payment, with the follow-up read its method needs.
     *
     * nothing is read for a charge that is already paid or closed: a Pix code
     * nobody can pay any more is not worth a request.
     *
     * @param array<mixed> $body
     * @param Money|null $amount
     * @return Payment
     */
    private function payment(array $body, ?Money $amount = null): Payment
    {
        $id     = PaymentResponse::id($body, 'id');
        $method = AsaasPaymentRequest::method(PaymentResponse::string($body, 'billingType'));
        $status = InvoiceStatusEnum::of(PaymentResponse::string($body, 'status'));
        $open   = !$status->isPaid() && !$status->isFinal();

        $pix     = null;
        $boleto  = null;
        $missing = [];

        if ($id !== null && $open && $method === Method::PIX) {
            $pix = PaymentResponse::followUp(fn (): array => $this->charge()->getQrCodePix($id));

            if ($pix === null) {
                $missing[] = 'pixCopyPaste';
            }
        }

        if ($id !== null && $open && $method === Method::BOLETO) {
            $boleto = PaymentResponse::followUp(fn (): array => [
                'identificationField' => $this->charge()->getDigitableLine($id),
            ]);

            if ($boleto === null) {
                $missing[] = 'boletoLine';
            }
        }

        return AsaasPaymentRequest::fromResponse($body, $pix, $boleto, $missing, $amount);
    }

    /**
     * webhook
     *
     * @param array<mixed> $webhook
     * @return Webhook
     */
    public function webhook(array $webhook = []): Webhook
    {
        return new Webhook($this->token, $webhook, $this->sandbox, $this->client);
    }

    /**
     * pix
     *
     * @return Pix
     */
    public function pix(): Pix
    {
        return new Pix($this->token, $this->sandbox, $this->client);
    }

    /**
     * subscription
     *
     * @return Subscription
     */
    public function subscription(): Subscription
    {
        return new Subscription($this->token, $this->sandbox, $this->client);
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
        return AsaasWebhookEventRequest::parse($payload);
    }

    /**
     * the payment an Asaas event is about.
     *
     * the notification carries the payment whole, so this is for who wants
     * the current state. Events of other resources — a transfer, a
     * subscription — carry no `payment` and answer null.
     *
     * @param Event $event
     * @return Payment|null
     * @throws ApiException|ValidationException
     */
    public function lookupEvent(Event $event): ?Payment
    {
        $id = EventRequest::id($event->get('payment.id'));

        return $id === null ? null : $this->findPayment($id);
    }
}
